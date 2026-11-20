<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;

/**
 * The only place that turns tokens and rates into money.
 */
final class CostCalculator
{
    public const TOKEN_TYPES = [
        'input_text_tokens',
        'input_image_tokens',
        'output_tokens',
        'reasoning_tokens',
    ];

    public const MARKUP = '1.25';

    public function estimate(string $prompt, string $size, string $quality, int $referenceCount, Pricing $pricing): Estimate
    {
        [$textMin, $textMax] = $this->textTokenRange($prompt, $pricing);
        $image = $pricing->tokensPerReferenceImage * $referenceCount;
        $output = $pricing->outputTokens[$quality][$size];
        $reasoning = $pricing->reasoningTokens[$quality];

        $min = [
            'input_text_tokens' => $textMin,
            'input_image_tokens' => $image,
            'output_tokens' => $output,
            'reasoning_tokens' => $reasoning['min'],
        ];
        $max = [
            'input_text_tokens' => $textMax,
            'input_image_tokens' => $image,
            'output_tokens' => $output,
            'reasoning_tokens' => $reasoning['max'],
        ];

        $providerMin = $this->actualCost($min, $pricing->rates);
        $providerMax = $this->actualCost($max, $pricing->rates);

        $chargeByType = [];
        foreach (self::TOKEN_TYPES as $type) {
            $chargeByType[$type] = [
                'min' => $this->withMarkup($this->actualCost([$type => $min[$type]], $pricing->rates)),
                'max' => $this->withMarkup($this->actualCost([$type => $max[$type]], $pricing->rates)),
            ];
        }

        return new Estimate(
            tokensMin: $min,
            tokensMax: $max,
            providerCostMinNano: $providerMin,
            providerCostMaxNano: $providerMax,
            chargeMinNano: $this->withMarkup($providerMin),
            chargeMaxNano: $this->withMarkup($providerMax),
            chargeByType: $chargeByType,
        );
    }

    /**
     * Text tokens are estimated from the Unicode character count (not bytes):
     * e = ceil(chars / 4), and the real count is within ±15% of e.
     *
     * @return array{0: int, 1: int}
     */
    public function textTokenRange(string $prompt, Pricing $pricing): array
    {
        $chars = mb_strlen($prompt, 'UTF-8');
        $perToken = $pricing->charactersPerTextToken;
        $estimate = intdiv($chars + $perToken - 1, $perToken);

        $variance = BigDecimal::of($pricing->textTokenVariance);
        $e = BigDecimal::of($estimate);

        return [
            $e->multipliedBy(BigDecimal::one()->minus($variance))->toScale(0, RoundingMode::Floor)->toInt(),
            $e->multipliedBy(BigDecimal::one()->plus($variance))->toScale(0, RoundingMode::Ceiling)->toInt(),
        ];
    }

    /**
     * Exact provider cost in nanodollars: Σ tokens × rate (USD per 1M tokens) / 1,000,000.
     * Always pass the generation's own rates for an actual cost, never current pricing.
     *
     * @param  array<string, int|null>  $usage  token type => tokens (missing types count as 0)
     * @param  array<string, string>  $rates  token type => USD per 1M tokens, decimal strings
     */
    public function actualCost(array $usage, array $rates): int
    {
        $usd = BigDecimal::zero();

        foreach (self::TOKEN_TYPES as $type) {
            $tokens = (int) ($usage[$type] ?? 0);
            if ($tokens === 0) {
                continue;
            }

            $usd = $usd->plus(BigDecimal::of($rates[$type])->multipliedBy($tokens));
        }

        // tokens × rate is "USD per million"; × 1,000 turns it into nanodollars
        // (÷ 1,000,000 for USD, × 1,000,000,000 for nano). Pixelforge prices are exact,
        // so a remainder means something is wrong: fail loudly instead of rounding.
        return $usd->multipliedBy(1000)->toScale(0, RoundingMode::Unnecessary)->toInt();
    }

    /**
     * User price = provider cost × 1.25, rounded up to a whole nanodollar only when
     * it is not already exact. Rounding up means we never charge less than cost + 25%,
     * and by at most one nanodollar more. This is the only rounding in the money path.
     */
    public function withMarkup(int $providerNano): int
    {
        return BigDecimal::of($providerNano)
            ->multipliedBy(self::MARKUP)
            ->toScale(0, RoundingMode::Ceiling)
            ->toInt();
    }
}
