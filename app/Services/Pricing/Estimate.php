<?php

declare(strict_types=1);

namespace App\Services\Pricing;

/**
 * Price range shown before submitting. Min and max are computed independently per
 * token type, so the max is a hard upper bound on what the user can be charged.
 */
final readonly class Estimate
{
    /**
     * @param  array<string, int>  $tokensMin  token type => tokens
     * @param  array<string, int>  $tokensMax  token type => tokens
     * @param  array<string, array{min: int, max: int}>  $chargeByType  token type => user price range (nano)
     */
    public function __construct(
        public array $tokensMin,
        public array $tokensMax,
        public int $providerCostMinNano,
        public int $providerCostMaxNano,
        public int $chargeMinNano,
        public int $chargeMaxNano,
        public array $chargeByType,
    ) {}
}
