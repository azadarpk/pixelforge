<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
use App\Models\User;
use App\Services\Billing\InsufficientBalanceException;
use App\Services\Billing\Ledger;
use App\Services\Pricing\CostCalculator;
use App\Services\Pricing\PricingCatalog;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class CreateGeneration
{
    public function __construct(
        private readonly PricingCatalog $pricing,
        private readonly CostCalculator $calculator,
        private readonly Ledger $ledger,
    ) {}

    /**
     * @param  array{prompt: string, size: string, quality: string, reference_images?: list<string>}  $input  validated input
     *
     * @throws InsufficientBalanceException
     */
    public function handle(User $user, array $input): Generation
    {
        $references = array_values($input['reference_images'] ?? []);
        $estimate = $this->calculator->estimate(
            $input['prompt'],
            $input['size'],
            $input['quality'],
            count($references),
            $this->pricing->current(),
        );

        // The row exists before we ever call Pixelforge, so a webhook that beats the
        // create response can still be matched (via metadata.local_id = uuid).
        $generation = DB::transaction(function () use ($user, $input, $references, $estimate): Generation {
            $generation = $user->generations()->create([
                'uuid' => (string) Str::uuid(),
                'status' => GenerationStatus::Submitting,
                'prompt' => $input['prompt'],
                'size' => $input['size'],
                'quality' => $input['quality'],
                'reference_images' => $references,
                'estimated_cost_min_nano' => $estimate->providerCostMinNano,
                'estimated_cost_max_nano' => $estimate->providerCostMaxNano,
                'estimated_charge_min_nano' => $estimate->chargeMinNano,
                'estimated_charge_max_nano' => $estimate->chargeMaxNano,
            ]);

            // Hold the maximum: the actual price can never exceed it, so a generation can't
            // push the balance below zero. Throws (rolling the row back) if it's too low.
            $this->ledger->reserve($generation, $estimate->chargeMaxNano);

            return $generation;
        });

        // Dispatched only after commit so the worker can never pick up a row that
        // doesn't exist yet (or was rolled back).
        SubmitGenerationToPixelforge::dispatch($generation)->afterCommit();

        return $generation;
    }
}
