<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\ApplyGenerationSnapshot;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Webhooks aren't guaranteed, and a worker can die mid-retry. Every minute this polls
 * generations that have gone quiet and re-dispatches submissions that stalled.
 */
final class ReconcileGenerations extends Command
{
    protected $signature = 'generations:reconcile';

    protected $description = 'Poll Pixelforge for stale generations and re-dispatch stuck submissions';

    /** The 60 requests/minute limit is per account, shared with live traffic. */
    public const MAX_CALLS_PER_RUN = 20;

    public const STALE_AFTER_MINUTES = 2;

    public function handle(PixelforgeClient $client, ApplyGenerationSnapshot $apply): int
    {
        $budget = self::MAX_CALLS_PER_RUN;
        $staleBefore = now()->subMinutes(self::STALE_AFTER_MINUTES);

        $stale = Generation::query()
            ->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing])
            ->whereNotNull('pixelforge_id')
            ->where('updated_at', '<', $staleBefore)
            ->orderBy('updated_at')
            ->limit($budget)
            ->get();

        foreach ($stale as $generation) {
            $budget--;

            try {
                $apply->handle($generation, $client->getGeneration($generation->pixelforge_id));
            } catch (PixelforgeException $e) {
                Log::warning('Reconcile could not fetch a generation.', ['id' => $generation->pixelforge_id, 'code' => $e->errorCode]);

                if ($e->errorCode === PixelforgeException::RATE_LIMIT) {
                    return self::SUCCESS;
                }
            }

            // Touch so a generation that's legitimately still processing (e.g. [slow])
            // goes to the back of the line instead of hogging the budget every run.
            $generation->touch();
        }

        // The submit job touches its row on every try, so an untouched "submitting" row
        // has no job in flight. Re-dispatching is safe: the Idempotency-Key is reused.
        $stuck = Generation::query()
            ->where('status', GenerationStatus::Submitting)
            ->where('updated_at', '<', $staleBefore)
            ->orderBy('updated_at')
            ->limit(max(0, $budget))
            ->get();

        foreach ($stuck as $generation) {
            $generation->touch();
            SubmitGenerationToPixelforge::dispatch($generation);
        }

        $this->info(sprintf('Polled %d, re-dispatched %d.', $stale->count(), $stuck->count()));

        return self::SUCCESS;
    }
}
