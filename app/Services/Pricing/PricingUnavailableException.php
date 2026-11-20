<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use RuntimeException;
use Throwable;

final class PricingUnavailableException extends RuntimeException
{
    public function __construct(?Throwable $previous = null)
    {
        parent::__construct("Pixelforge's prices are unavailable right now. Nothing was submitted and you were not charged.", 0, $previous);
    }
}
