<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\ApplyGenerationSnapshot;
use App\Enums\ErrorSource;
use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Webhooks aren't guaranteed, and a worker can die mid-retry. Every minute this polls
 * generations that have gone quiet, looks for submissions we gave up on that Pixelforge
 * may have created anyway, and re-dispatches submissions that stalled.
 */
final class ReconcileGenerations extends Command
{
    protected $signature = 'generations:reconcile';

    protected $description = 'Poll Pixelforge for stale generations and re-dispatch stuck submissions';

    /** The 60 requests/minute limit is per account, shared with live traffic. */
    public const MAX_CALLS_PER_RUN = 20;

    public const STALE_AFTER_MINUTES = 2;

    /**
     * Pixelforge retries a webhook for ~27 minutes and processing takes at most ~90 s,
     * so after two hours a give-up we haven't matched is treated as never created.
     */
    public const RESCUE_WINDOW_HOURS = 2;

    public const MAX_RESCUE_PAGES = 3;

    /**
     * Errors that prove Pixelforge holds no generation for our key: if an earlier attempt
     * had created one, the retry with the same Idempotency-Key would have been replayed
     * (202) instead of rejected.
     */
    private const DEFINITIVE_REJECTIONS = [
        PixelforgeException::CONTENT_POLICY,
        PixelforgeException::DAILY_LIMIT,
        PixelforgeException::VALIDATION_FAILED,
        PixelforgeException::IDEMPOTENCY_KEY_REUSED,
        PixelforgeException::INVALID_API_KEY,
    ];

    private int $budget = self::MAX_CALLS_PER_RUN;

    public function handle(PixelforgeClient $client, ApplyGenerationSnapshot $apply): int
    {
        $this->budget = self::MAX_CALLS_PER_RUN;

        try {
            $polled = $this->pollStale($client, $apply);
            $rescued = $this->rescueAbandonedSubmissions($client, $apply);
        } catch (PixelforgeException $e) {
            // Only a rate limit gets here: stop and leave the rest for the next run.
            Log::warning('Reconcile stopped: Pixelforge rate limit.', ['code' => $e->errorCode]);

            return self::SUCCESS;
        }

        $redispatched = $this->redispatchStuck();

        $this->info(sprintf('Polled %d, rescued %d, re-dispatched %d.', $polled, $rescued, $redispatched));

        return self::SUCCESS;
    }

    private function pollStale(PixelforgeClient $client, ApplyGenerationSnapshot $apply): int
    {
        $stale = Generation::query()
            ->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing])
            ->whereNotNull('pixelforge_id')
            ->where('updated_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->orderBy('updated_at')
            ->limit($this->budget)
            ->get();

        foreach ($stale as $generation) {
            $this->budget--;

            try {
                $apply->handle($generation, $client->getGeneration($generation->pixelforge_id));
            } catch (PixelforgeException $e) {
                Log::warning('Reconcile could not fetch a generation.', ['id' => $generation->pixelforge_id, 'code' => $e->errorCode]);

                if ($e->errorCode === PixelforgeException::RATE_LIMIT) {
                    throw $e;
                }
            }

            // Touch so a generation that's legitimately still processing (e.g. [slow])
            // goes to the back of the line instead of hogging the budget every run.
            $generation->touch();
        }

        return $stale->count();
    }

    /**
     * We gave up submitting without learning a Pixelforge id, but a timed-out request may
     * have created the generation anyway. If its webhooks are lost too, Pixelforge would
     * bill us for an image we never charged for. There's no id to poll, so scan the
     * newest generations for our uuid in metadata.local_id.
     */
    private function rescueAbandonedSubmissions(PixelforgeClient $client, ApplyGenerationSnapshot $apply): int
    {
        /** @var Collection<string, Generation> $candidates */
        $candidates = Generation::query()
            ->where('status', GenerationStatus::Failed)
            ->where('error_source', ErrorSource::Submission)
            ->whereNull('pixelforge_id')
            ->whereNotIn('error_code', self::DEFINITIVE_REJECTIONS)
            ->where('completed_at', '>=', now()->subHours(self::RESCUE_WINDOW_HOURS))
            ->get()
            ->keyBy('uuid');

        if ($candidates->isEmpty()) {
            return 0;
        }

        // Pixelforge can only have created it after our row existed, so once a page
        // reaches generations older than our oldest candidate there's nothing left to find.
        $oldest = $candidates->min('created_at');
        $rescued = 0;
        $cursor = null;
        $pages = 0;

        do {
            if ($this->budget <= 0 || $pages >= self::MAX_RESCUE_PAGES) {
                break;
            }

            $this->budget--;
            $pages++;
            try {
                $page = $client->listGenerations($cursor);
            } catch (PixelforgeException $e) {
                Log::warning('Reconcile could not list generations.', ['code' => $e->errorCode]);

                if ($e->errorCode === PixelforgeException::RATE_LIMIT) {
                    throw $e;
                }

                break;
            }

            $objects = $page['data'] ?? [];

            foreach ($objects as $object) {
                $localId = $object['metadata']['local_id'] ?? null;

                if (is_string($localId) && $candidates->has($localId)) {
                    $apply->handle($candidates->pull($localId), $object);
                    $rescued++;
                }
            }

            $last = end($objects);
            $reachedOlder = $last === false || CarbonImmutable::parse($last['created_at'])->lt($oldest);
            $cursor = ($page['has_more'] ?? false) ? ($page['next_cursor'] ?? null) : null;
        } while ($cursor !== null && ! $reachedOlder && $candidates->isNotEmpty());

        if ($rescued > 0) {
            Log::warning('Reconcile found generations Pixelforge created after we gave up submitting.', ['count' => $rescued]);
        }

        return $rescued;
    }

    /**
     * The submit job touches its row on every try, so an untouched "submitting" row
     * has no job in flight. Re-dispatching is safe: the Idempotency-Key is reused.
     */
    private function redispatchStuck(): int
    {
        $stuck = Generation::query()
            ->where('status', GenerationStatus::Submitting)
            ->where('updated_at', '<', now()->subMinutes(self::STALE_AFTER_MINUTES))
            ->orderBy('updated_at')
            ->limit(max(0, $this->budget))
            ->get();

        foreach ($stuck as $generation) {
            $generation->touch();
            SubmitGenerationToPixelforge::dispatch($generation);
        }

        return $stuck->count();
    }
}
