<?php

declare(strict_types=1);

namespace App\Services\Pixelforge;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use RuntimeException;

final class PixelforgeException extends RuntimeException
{
    public const OVERLOADED = 'overloaded';

    public const RATE_LIMIT = 'rate_limit_exceeded';

    public const CONCURRENCY_LIMIT = 'concurrency_limit_exceeded';

    public const DAILY_LIMIT = 'daily_limit_exceeded';

    public const CONTENT_POLICY = 'content_policy_violation';

    public const VALIDATION_FAILED = 'validation_failed';

    public const IDEMPOTENCY_KEY_REUSED = 'idempotency_key_reused';

    public const INVALID_API_KEY = 'invalid_api_key';

    public const NOT_FOUND = 'not_found';

    /** Our own code for timeouts and connection errors: no response at all. */
    public const CONNECTION_ERROR = 'connection_error';

    public function __construct(
        public readonly ?int $httpStatus,
        public readonly string $errorCode,
        string $message,
        public readonly ?int $retryAfter = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function fromResponse(Response $response): self
    {
        $error = $response->json('error');
        $retryAfter = $response->header('Retry-After');

        return new self(
            httpStatus: $response->status(),
            errorCode: is_array($error) && is_string($error['code'] ?? null) ? $error['code'] : 'http_'.$response->status(),
            message: is_array($error) && is_string($error['message'] ?? null) ? $error['message'] : 'Unexpected Pixelforge response.',
            retryAfter: ctype_digit($retryAfter) ? (int) $retryAfter : null,
        );
    }

    public static function connection(ConnectionException $e): self
    {
        return new self(null, self::CONNECTION_ERROR, $e->getMessage(), null, $e);
    }

    /**
     * No response, or a 5xx other than "overloaded": Pixelforge may or may not have
     * created the generation. Only safe to retry because we reuse the Idempotency-Key.
     */
    public function isAmbiguous(): bool
    {
        if ($this->errorCode === self::CONNECTION_ERROR) {
            return true;
        }

        return $this->httpStatus !== null && $this->httpStatus >= 500 && $this->errorCode !== self::OVERLOADED;
    }

    public function isRetryable(): bool
    {
        return $this->isAmbiguous() || in_array($this->errorCode, [
            self::OVERLOADED,
            self::RATE_LIMIT,
            self::CONCURRENCY_LIMIT,
        ], true);
    }

    /** Pixelforge definitely did not create anything and retrying won't help. */
    public function isDefinitiveRejection(): bool
    {
        return ! $this->isRetryable();
    }
}
