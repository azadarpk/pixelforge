<?php

declare(strict_types=1);

namespace App\Support;

use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * All money in the app is an integer number of nanodollars (1 USD = 1,000,000,000).
 * Pixelforge's smallest price step is $0.000001, so nanodollars give 1000× headroom
 * while still fitting comfortably in a signed 64-bit integer.
 */
final class Nanodollars
{
    public const PER_USD = 1_000_000_000;

    /**
     * Converts an exact USD decimal string (e.g. "0.046125000") to nanodollars.
     * Throws if the value has precision below one nanodollar instead of silently rounding.
     */
    public static function fromUsd(string $usd): int
    {
        try {
            return BigDecimal::of($usd)
                ->multipliedBy(self::PER_USD)
                ->toScale(0, RoundingMode::Unnecessary)
                ->toInt();
        } catch (MathException $e) {
            throw new InvalidArgumentException("Cannot represent {$usd} USD exactly in nanodollars.", 0, $e);
        }
    }

    public static function toDecimal(int $nano): BigDecimal
    {
        return BigDecimal::ofUnscaledValue($nano, 9);
    }

    /** Plain decimal string without a currency sign, e.g. "0.467343750". */
    public static function toUsd(int $nano, int $scale = 9): string
    {
        return (string) self::toDecimal($nano)->toScale($scale, RoundingMode::HalfUp);
    }

    /** User-facing price, 4 decimals (display only — never stored or reused in arithmetic). */
    public static function format(int $nano): string
    {
        return self::withSign($nano, 4, RoundingMode::HalfUp);
    }

    /**
     * For "at most" amounts: rounded up, so the shown maximum is never below the real one
     * ($0.467343750 shows as $0.4674, not $0.4673).
     */
    public static function formatUp(int $nano): string
    {
        return self::withSign($nano, 4, RoundingMode::Ceiling);
    }

    /** For "at least" amounts and balances: rounded down, so we never show more than there is. */
    public static function formatDown(int $nano): string
    {
        return self::withSign($nano, 4, RoundingMode::Floor);
    }

    /** Exact price, 9 decimals: used in tooltips and the admin report. */
    public static function formatExact(int $nano): string
    {
        return self::withSign($nano, 9, RoundingMode::Unnecessary);
    }

    private static function withSign(int $nano, int $scale, RoundingMode $mode): string
    {
        // Round the signed value, so "up" and "down" keep their meaning for negatives.
        $usd = (string) self::toDecimal($nano)->toScale($scale, $mode);

        return str_starts_with($usd, '-') ? '-$'.substr($usd, 1) : '$'.$usd;
    }
}
