<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use Brick\Math\BigDecimal;
use InvalidArgumentException;

/**
 * Typed snapshot of GET /v1/pricing. Rates stay decimal strings (USD per 1M tokens)
 * so they never pass through a float.
 */
final readonly class Pricing
{
    /**
     * @param  array<string, string>  $rates  token type => USD per 1M tokens
     * @param  array<string, array<string, int>>  $outputTokens  quality => size => tokens
     * @param  array<string, array{min: int, max: int}>  $reasoningTokens  quality => range
     */
    public function __construct(
        public array $rates,
        public int $charactersPerTextToken,
        public string $textTokenVariance,
        public int $tokensPerReferenceImage,
        public array $outputTokens,
        public array $reasoningTokens,
    ) {}

    /** @param array<string, mixed> $data the decoded /v1/pricing response */
    public static function fromArray(array $data): self
    {
        $tokens = $data['tokens'] ?? null;

        if (! is_array($data['rates'] ?? null) || ! is_array($tokens)) {
            throw new InvalidArgumentException('Malformed Pixelforge pricing response.');
        }

        $rates = [];
        foreach (CostCalculator::TOKEN_TYPES as $type) {
            $rates[$type] = (string) $data['rates'][$type];
        }

        $reasoning = [];
        foreach ($tokens['reasoning'] as $quality => $range) {
            $reasoning[$quality] = ['min' => (int) $range['min'], 'max' => (int) $range['max']];
        }

        return new self(
            rates: $rates,
            charactersPerTextToken: (int) $tokens['characters_per_text_token'],
            textTokenVariance: self::decimalString($tokens['text_token_variance']),
            tokensPerReferenceImage: (int) $tokens['per_reference_image'],
            outputTokens: array_map(fn (array $sizes) => array_map('intval', $sizes), $tokens['output']),
            reasoningTokens: $reasoning,
        );
    }

    /**
     * The variance is a ratio, not money, but it feeds BigDecimal math. JSON decodes
     * 0.15 as a float, so take its shortest decimal form ("0.15"), not the binary value.
     */
    private static function decimalString(float|int|string $value): string
    {
        return is_float($value) ? (string) BigDecimal::fromFloatShortest($value) : (string) $value;
    }

    /** @return array<string, mixed> same shape as the API response, for caching */
    public function toArray(): array
    {
        return [
            'rates' => $this->rates,
            'tokens' => [
                'characters_per_text_token' => $this->charactersPerTextToken,
                'text_token_variance' => $this->textTokenVariance,
                'per_reference_image' => $this->tokensPerReferenceImage,
                'output' => $this->outputTokens,
                'reasoning' => $this->reasoningTokens,
            ],
        ];
    }
}
