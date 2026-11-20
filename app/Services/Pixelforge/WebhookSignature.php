<?php

declare(strict_types=1);

namespace App\Services\Pixelforge;

final class WebhookSignature
{
    public const TOLERANCE_SECONDS = 300;

    public function __construct(private readonly string $secret) {}

    /**
     * Header format: "t=<unix ts>,v1=<hex hmac-sha256 of "{t}.{rawBody}">".
     * Must be given the raw body: re-encoding decoded JSON would change the bytes.
     */
    public function verify(string $rawBody, ?string $header, int $now): bool
    {
        if ($this->secret === '' || $header === null || $header === '') {
            return false;
        }

        $timestamp = null;
        $signatures = [];
        foreach (explode(',', $header) as $part) {
            [$key, $value] = array_pad(explode('=', trim($part), 2), 2, '');
            if ($key === 't') {
                $timestamp = $value;
            } elseif ($key === 'v1') {
                $signatures[] = $value;
            }
        }

        if ($timestamp === null || ! ctype_digit($timestamp) || $signatures === []) {
            return false;
        }

        // Rejecting old timestamps limits replay of a captured request.
        if (abs($now - (int) $timestamp) > self::TOLERANCE_SECONDS) {
            return false;
        }

        $expected = hash_hmac('sha256', $timestamp.'.'.$rawBody, $this->secret);

        foreach ($signatures as $signature) {
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    /** Builds a header the same way Pixelforge does (used by tests and local tooling). */
    public function sign(string $rawBody, int $timestamp): string
    {
        return 't='.$timestamp.',v1='.hash_hmac('sha256', $timestamp.'.'.$rawBody, $this->secret);
    }
}
