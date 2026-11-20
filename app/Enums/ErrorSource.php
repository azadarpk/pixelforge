<?php

declare(strict_types=1);

namespace App\Enums;

enum ErrorSource: string
{
    /** Pixelforge accepted the generation and then failed it. */
    case Provider = 'provider';

    /** We gave up submitting it (rejected, or retries exhausted). */
    case Submission = 'submission';
}
