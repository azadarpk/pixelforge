<?php

declare(strict_types=1);

namespace App\Enums;

enum GenerationStatus: string
{
    /** Local only: the row exists but Pixelforge hasn't accepted it yet (or we're retrying). */
    case Submitting = 'submitting';
    case Queued = 'queued';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    /** Statuses only ever move to a higher rank; equal-rank finals never replace each other. */
    public function rank(): int
    {
        return match ($this) {
            self::Submitting => 0,
            self::Queued => 1,
            self::Processing => 2,
            self::Succeeded, self::Failed => 3,
        };
    }

    public function isFinal(): bool
    {
        return $this === self::Succeeded || $this === self::Failed;
    }

    public function label(): string
    {
        return match ($this) {
            self::Submitting, self::Queued => 'Queued',
            self::Processing => 'Processing',
            self::Succeeded => 'Succeeded',
            self::Failed => 'Failed',
        };
    }
}
