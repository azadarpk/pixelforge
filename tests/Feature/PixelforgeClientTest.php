<?php

use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    $this->client = new PixelforgeClient('https://pixelforge.test/v1', 'pk_test');
});

function errorResponse(string $code, int $status, array $headers = [])
{
    return Http::response(['error' => ['type' => 'error', 'code' => $code, 'message' => "It said {$code}"]], $status, $headers);
}

it('sends the idempotency key, auth and only documented parameters', function () {
    Http::fake(['pixelforge.test/*' => Http::response(pixelforgeObject(), 202)]);

    $this->client->createGeneration([
        'prompt' => 'hello',
        'size' => '1024x1024',
        'quality' => 'low',
        'reference_images' => [],
        'metadata' => ['local_id' => 'uuid-1'],
        'user_id' => 5, // not a Pixelforge parameter: must be dropped
    ], 'uuid-1');

    Http::assertSent(fn (Request $r) => $r->url() === 'https://pixelforge.test/v1/generations'
        && $r->method() === 'POST'
        && $r->header('Idempotency-Key') === ['uuid-1']
        && $r->header('Authorization') === ['Bearer pk_test']
        && array_keys($r->data()) === ['prompt', 'size', 'quality', 'reference_images', 'metadata']);
});

it('maps each error code', function (string $code, int $status, ?string $retryAfter, bool $retryable, bool $ambiguous) {
    Http::fake(['pixelforge.test/*' => errorResponse($code, $status, $retryAfter ? ['Retry-After' => $retryAfter] : [])]);

    try {
        $this->client->createGeneration(['prompt' => 'x'], 'k');
        $this->fail('Expected an exception');
    } catch (PixelforgeException $e) {
        expect($e->errorCode)->toBe($code)
            ->and($e->httpStatus)->toBe($status)
            ->and($e->retryAfter)->toBe($retryAfter === null ? null : (int) $retryAfter)
            ->and($e->isRetryable())->toBe($retryable)
            ->and($e->isAmbiguous())->toBe($ambiguous)
            ->and($e->isDefinitiveRejection())->toBe(! $retryable);
    }
})->with([
    'overloaded' => ['overloaded', 503, '2', true, false],
    'rate limit' => ['rate_limit_exceeded', 429, '12', true, false],
    'concurrency' => ['concurrency_limit_exceeded', 429, '5', true, false],
    'daily limit' => ['daily_limit_exceeded', 429, '3600', false, false],
    'content policy' => ['content_policy_violation', 400, null, false, false],
    'validation' => ['validation_failed', 422, null, false, false],
    'idempotency reused' => ['idempotency_key_reused', 409, null, false, false],
    'invalid key' => ['invalid_api_key', 401, null, false, false],
    'internal error' => ['internal_error', 500, null, true, true],
]);

it('treats a connection error as ambiguous and retryable', function () {
    Http::fake(['pixelforge.test/*' => Http::failedConnection()]);

    try {
        $this->client->createGeneration(['prompt' => 'x'], 'k');
        $this->fail('Expected an exception');
    } catch (PixelforgeException $e) {
        expect($e->errorCode)->toBe(PixelforgeException::CONNECTION_ERROR)
            ->and($e->isAmbiguous())->toBeTrue()
            ->and($e->isRetryable())->toBeTrue();
    }
});

it('treats a 5xx without an error body as ambiguous', function () {
    Http::fake(['pixelforge.test/*' => Http::response('Bad gateway', 502)]);

    expect(fn () => $this->client->getGeneration('gen_1'))
        ->toThrow(fn (PixelforgeException $e) => expect($e->isAmbiguous())->toBeTrue());
});
