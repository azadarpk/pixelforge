<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\ErrorSource;
use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\Billing\Ledger;
use App\Services\Pricing\CostCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use UnexpectedValueException;

/**
 * The single code path that changes a generation's status — used by the webhook,
 * the submit job (202 and idempotent replays) and the reconcile poller.
 *
 * Charging happens only on the transition *into* succeeded, under a row lock, so
 * duplicate or racing snapshots can't charge twice (the ledger's unique index is
 * the last line of defence).
 */
final class ApplyGenerationSnapshot
{
    public const PROVIDER_FAILURE_MESSAGE = "Pixelforge couldn't generate this image. You were not charged.";

    public function __construct(
        private readonly CostCalculator $calculator,
        private readonly Ledger $ledger,
    ) {}

    /**
     * @param  array<string, mixed>  $object  a Pixelforge generation object
     */
    public function handle(Generation $generation, array $object): Generation
    {
        return DB::transaction(function () use ($generation, $object): Generation {
            $generation = Generation::query()->whereKey($generation->id)->lockForUpdate()->firstOrFail();
            $incoming = GenerationStatus::from($object['status']);

            if ($generation->status->isFinal()) {
                if (! $generation->isAmbiguousLocalFailure()) {
                    return $generation;
                }
            } elseif ($incoming->rank() <= $generation->status->rank()) {
                return $generation;
            }

            $generation->fill([
                'pixelforge_id' => $generation->pixelforge_id ?? $object['id'],
                'status' => $incoming,
                'rates' => $object['rates'] ?? $generation->rates,
                'started_at' => $this->time($object['started_at'] ?? null),
                'completed_at' => $this->time($object['completed_at'] ?? null),
                'image_url' => $object['image_url'] ?? null,
                'image_url_expires_at' => $this->time($object['image_url_expires_at'] ?? null),
                'error_source' => null,
                'error_code' => null,
                'error_message' => null,
                'provider_cost_nano' => null,
                'charge_nano' => null,
            ]);

            if ($incoming === GenerationStatus::Succeeded) {
                $this->recordSuccess($generation, $object['usage'] ?? null);
            } elseif ($incoming === GenerationStatus::Failed) {
                $this->recordFailure(
                    $generation,
                    ErrorSource::Provider,
                    $object['error']['code'] ?? 'generation_failed',
                    self::PROVIDER_FAILURE_MESSAGE,
                );
            }

            $generation->save();

            return $generation;
        });
    }

    /**
     * We gave up submitting (rejected or retries exhausted). Goes through the same lock
     * so it can't overwrite a snapshot that arrived in the meantime.
     */
    public function failSubmission(Generation $generation, string $errorCode, string $message): Generation
    {
        return DB::transaction(function () use ($generation, $errorCode, $message): Generation {
            $generation = Generation::query()->whereKey($generation->id)->lockForUpdate()->firstOrFail();

            if ($generation->status !== GenerationStatus::Submitting) {
                return $generation;
            }

            $generation->status = GenerationStatus::Failed;
            $this->recordFailure($generation, ErrorSource::Submission, $errorCode, $message);
            $generation->completed_at = now();
            $generation->save();

            return $generation;
        });
    }

    private function recordSuccess(Generation $generation, mixed $usage): void
    {
        // A succeeded generation is billed by Pixelforge, so missing usage or rates must
        // never quietly become a $0 charge. Throwing rolls back; the webhook answers 500
        // and Pixelforge redelivers.
        foreach (CostCalculator::TOKEN_TYPES as $type) {
            if (! is_int($usage[$type] ?? null) || ! is_string($generation->rates[$type] ?? null)) {
                throw new UnexpectedValueException("Succeeded generation {$generation->uuid} has no usable {$type} usage or rate.");
            }
        }

        foreach (CostCalculator::TOKEN_TYPES as $type) {
            $generation->{$type} = $usage[$type];
        }

        // The generation's own rates (fixed by Pixelforge at creation), never current pricing.
        $providerCost = $this->calculator->actualCost($usage, $generation->rates);
        $generation->provider_cost_nano = $providerCost;
        $generation->charge_nano = $this->calculator->withMarkup($providerCost);

        // Release first, then charge: the reservation was the maximum, the charge is the actual.
        $this->ledger->releaseReservation($generation);
        $this->ledger->charge($generation, $generation->charge_nano);
    }

    private function recordFailure(Generation $generation, ErrorSource $source, string $code, string $message): void
    {
        $generation->error_source = $source;
        $generation->error_code = $code;
        $generation->error_message = $message;
        $generation->provider_cost_nano = 0;
        $generation->charge_nano = 0;

        $this->ledger->releaseReservation($generation);
    }

    private function time(?string $value): ?CarbonImmutable
    {
        return $value === null ? null : CarbonImmutable::parse($value)->utc();
    }
}
