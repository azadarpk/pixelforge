<?php

use App\Support\Nanodollars;

it('converts USD strings to nanodollars exactly', function () {
    expect(Nanodollars::fromUsd('0.373875000'))->toBe(373875000)
        ->and(Nanodollars::fromUsd('12.5'))->toBe(12500000000)
        ->and(Nanodollars::fromUsd('0'))->toBe(0)
        ->and(Nanodollars::fromUsd('0.000000001'))->toBe(1);
});

it('rejects precision below a nanodollar', function () {
    Nanodollars::fromUsd('0.0000000001');
})->throws(InvalidArgumentException::class);

it('formats for users and for the admin report', function () {
    expect(Nanodollars::format(467343750))->toBe('$0.4673')
        ->and(Nanodollars::formatExact(467343750))->toBe('$0.467343750')
        ->and(Nanodollars::format(-1000000000))->toBe('-$1.0000')
        ->and(Nanodollars::toUsd(169080000))->toBe('0.169080000');
});

it('rounds "at most" amounts up and "at least" amounts and balances down', function () {
    expect(Nanodollars::formatUp(467343750))->toBe('$0.4674')
        ->and(Nanodollars::formatDown(357781250))->toBe('$0.3577')
        ->and(Nanodollars::formatUp(467300000))->toBe('$0.4673')
        ->and(Nanodollars::formatDown(99999))->toBe('$0.0000')
        ->and(Nanodollars::formatDown(-1))->toBe('-$0.0001')
        ->and(Nanodollars::formatUp(-1))->toBe('$0.0000');
});
