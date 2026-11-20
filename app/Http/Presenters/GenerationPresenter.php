<?php

declare(strict_types=1);

namespace App\Http\Presenters;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\Pricing\CostCalculator;
use App\Services\Pricing\Estimate;
use App\Support\Nanodollars;

/**
 * Turns models into presentation-ready arrays for Inertia: Vue only displays, it
 * never formats or calculates money.
 */
final class GenerationPresenter
{
    public const TOKEN_LABELS = [
        'input_text_tokens' => 'Input text',
        'input_image_tokens' => 'Input images',
        'output_tokens' => 'Output image',
        'reasoning_tokens' => 'Reasoning',
    ];

    /** @return array<string, mixed> */
    public static function generation(Generation $g): array
    {
        $succeeded = $g->status === GenerationStatus::Succeeded;

        return [
            'id' => $g->id,
            'prompt' => $g->prompt,
            'size' => $g->size,
            'quality' => ucfirst($g->quality),
            'reference_count' => count($g->reference_images),
            'status' => $g->status->value,
            'status_label' => $g->status->label(),
            'status_hint' => self::statusHint($g),
            'is_final' => $g->status->isFinal(),
            'estimate' => self::range($g->estimated_charge_min_nano, $g->estimated_charge_max_nano),
            'charge' => $g->charge_nano === null ? null : [
                'display' => $g->charge_nano === 0 ? '$0.00 — not charged' : Nanodollars::format($g->charge_nano),
                'exact' => Nanodollars::formatExact($g->charge_nano),
            ],
            'tokens' => $succeeded ? array_map(
                fn (string $type) => [
                    'label' => self::TOKEN_LABELS[$type],
                    'count' => number_format((int) $g->{$type}),
                ],
                CostCalculator::TOKEN_TYPES,
            ) : [],
            'image_url' => $succeeded && ! $g->imageExpired() ? $g->image_url : null,
            'image_expired' => $succeeded && $g->imageExpired(),
            'error_message' => $g->error_message,
            'created_at' => $g->created_at->toIso8601String(),
            'completed_at' => $g->completed_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    public static function estimate(Estimate $estimate): array
    {
        $breakdown = [];
        foreach (CostCalculator::TOKEN_TYPES as $type) {
            $min = $estimate->tokensMin[$type];
            $max = $estimate->tokensMax[$type];
            $breakdown[] = [
                'type' => $type,
                'label' => self::TOKEN_LABELS[$type],
                'tokens' => $min === $max ? number_format($min) : number_format($min).' – '.number_format($max),
                'price' => self::range($estimate->chargeByType[$type]['min'], $estimate->chargeByType[$type]['max']),
            ];
        }

        return [
            'price' => self::range($estimate->chargeMinNano, $estimate->chargeMaxNano),
            'breakdown' => $breakdown,
        ];
    }

    /** @return array{min: string, max: string, display: string, exact: string} */
    public static function range(int $minNano, int $maxNano): array
    {
        if ($minNano === $maxNano) {
            $min = $max = Nanodollars::format($minNano);
        } else {
            // Round outwards: "at most" must never show less than the real maximum.
            $min = Nanodollars::formatDown($minNano);
            $max = Nanodollars::formatUp($maxNano);
        }

        return [
            'min' => $min,
            'max' => $max,
            'display' => $min === $max ? $min : "{$min} – {$max}",
            'exact' => Nanodollars::formatExact($minNano).' – '.Nanodollars::formatExact($maxNano),
        ];
    }

    private static function statusHint(Generation $g): ?string
    {
        return match ($g->status) {
            GenerationStatus::Submitting => $g->submit_attempts > 0
                ? 'Pixelforge is busy — retrying automatically'
                : 'Waiting for a free slot at Pixelforge',
            GenerationStatus::Queued => 'Waiting in Pixelforge\'s queue',
            GenerationStatus::Processing => 'Generating your image',
            default => null,
        };
    }
}
