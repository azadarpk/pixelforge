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
        return self::withSign($nano, 4);
    }

    /** Exact price, 9 decimals: used in tooltips and the admin report. */
    public static function formatExact(int $nano): string
    {
        return self::withSign($nano, 9);
    }

    private static function withSign(int $nano, int $scale): string
    {
        $usd = self::toUsd(abs($nano), $scale);

        return ($nano < 0 ? '-$' : '$').$usd;
    }
}
