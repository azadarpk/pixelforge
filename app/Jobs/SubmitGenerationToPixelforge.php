<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\ApplyGenerationSnapshot;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException as E;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SubmitGenerationToPixelforge implements ShouldQueue
{
    use Queueable;

    /** Attempts for overload / rate-limit / ambiguous errors before giving up. */
    public const MAX_ATTEMPTS = 8;

    /** Waiting for a free concurrency slot is normal, so it gets a time budget instead. */
    public const MAX_SLOT_WAIT_MINUTES = 10;

    public const MAX_BACKOFF_SECONDS = 60;

    /**
     * Unexpected exceptions (a bug, a database blip) rather than Pixelforge errors, which
     * handleError() deals with. Without a cap and a backoff the worker would retry at once,
     * re-sending the request each time and eating the account's shared rate limit.
     */
    public int $maxExceptions = 3;

    public function __construct(public Generation $generation) {}

    /** @return list<int> seconds to wait before retrying after an unexpected exception */
    public function backoff(): array
    {
        return [10, 30, 60];
    }

    /**
     * release() counts as an attempt, so a fixed $tries would cut off the concurrency
     * wait. This bounds the job by time instead; our own attempt cap is below.
     */
    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(30);
    }

    public function handle(PixelforgeClient $client, ApplyGenerationSnapshot $apply): void
    {
        $generation = $this->generation->fresh();

        // A webhook may have got here first, or another copy of this job already finished.
        if ($generation === null || $generation->status !== GenerationStatus::Submitting) {
            return;
        }

        // Touch on every try: the reconcile command treats a "submitting" row that hasn't
        // been touched for a while as having no job in flight.
        $generation->touch();

        try {
            // The uuid is both the Idempotency-Key and metadata.local_id, and it never
            // changes between retries, so Pixelforge creates (and bills) at most one generation.
            $object = $client->createGeneration([
                'prompt' => $generation->prompt,
                'size' => $generation->size,
                'quality' => $generation->quality,
                'reference_images' => $generation->reference_images,
                'metadata' => [
                    'local_id' => $generation->uuid,
                    'user_id' => (string) $generation->user_id,
                ],
            ], $generation->uuid);
        } catch (E $e) {
            $this->handleError($generation, $e, $apply);

            return;
        }

        $generation->forceFill(['submitted_at' => now()])->save();

        // A 202 (or an idempotent replay, possibly already finished) is just a snapshot.
        $apply->handle($generation, $object);
    }

    /** Called by the queue if the job crashes or runs past retryUntil(). */
    public function failed(?Throwable $e): void
    {
        app(ApplyGenerationSnapshot::class)->failSubmission(
            $this->generation,
            'submission_error',
            "We couldn't submit this generation to Pixelforge. Please try again. You were not charged.",
        );
    }

    private function handleError(Generation $generation, E $e, ApplyGenerationSnapshot $apply): void
    {
        if ($e->isRetryable() && ! $this->retriesExhausted($generation, $e)) {
            if ($e->errorCode !== E::CONCURRENCY_LIMIT) {
                $generation->increment('submit_attempts');
            }

            $this->release($this->delayFor($generation, $e));

            return;
        }

        $context = ['generation' => $generation->uuid, 'code' => $e->errorCode, 'message' => $e->getMessage()];

        if ($e->isRetryable()) {
            Log::warning('Gave up submitting a generation to Pixelforge.', $context);
        } elseif ($e->errorCode === E::INVALID_API_KEY) {
            Log::critical('Pixelforge rejected our API key.', $context);
        } elseif (! in_array($e->errorCode, [E::DAILY_LIMIT, E::CONTENT_POLICY], true)) {
            // validation_failed / idempotency_key_reused mean a bug on our side.
            Log::error('Pixelforge rejected a generation.', $context);
        }

        $apply->failSubmission($generation, $e->errorCode, self::messageFor($e));
    }

    private function retriesExhausted(Generation $generation, E $e): bool
    {
        if ($e->errorCode === E::CONCURRENCY_LIMIT) {
            return $generation->created_at->lt(now()->subMinutes(self::MAX_SLOT_WAIT_MINUTES));
        }

        return $generation->submit_attempts + 1 >= self::MAX_ATTEMPTS;
    }

    /** Exponential backoff (1, 2, 4 … 60 s), never sooner than Retry-After, plus jitter. */
    private function delayFor(Generation $generation, E $e): int
    {
        $backoff = $e->errorCode === E::CONCURRENCY_LIMIT
            ? 0
            : min(self::MAX_BACKOFF_SECONDS, 2 ** max(0, $generation->submit_attempts - 1));

        // Jitter spreads out jobs that hit the same limit at the same moment.
        return max($e->retryAfter ?? 1, $backoff) + random_int(0, 2);
    }

    public static function messageFor(E $e): string
    {
        return match ($e->errorCode) {
            E::DAILY_LIMIT => 'Daily generation limit reached. Try again tomorrow (UTC). You were not charged.',
            E::CONTENT_POLICY => 'Your prompt was rejected by the content policy. You were not charged.',
            E::OVERLOADED => 'Pixelforge is overloaded right now. Please try again in a few minutes. You were not charged.',
            E::RATE_LIMIT => 'Pixelforge is receiving too many requests. Please try again shortly. You were not charged.',
            E::CONCURRENCY_LIMIT => 'Pixelforge stayed busy for too long. Please try again. You were not charged.',
            default => $e->isAmbiguous()
                ? "We couldn't reach Pixelforge. Please try again. You were not charged."
                : 'Something went wrong on our side while submitting. You were not charged.',
        };
    }
}
