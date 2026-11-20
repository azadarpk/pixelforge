<?php

declare(strict_types=1);

namespace App\Services\Billing;

use App\Support\Nanodollars;
use RuntimeException;

final class InsufficientBalanceException extends RuntimeException
{
    public function __construct(
        public readonly int $balanceNano,
        public readonly int $requiredNano,
    ) {
        parent::__construct(sprintf(
            'This generation can cost up to %s but your balance is %s. Buy credits to continue.',
            Nanodollars::formatUp($requiredNano),
            Nanodollars::formatDown($balanceNano),
        ));
    }
}
