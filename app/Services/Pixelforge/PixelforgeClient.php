<?php

declare(strict_types=1);

namespace App\Services\Pixelforge;

use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Http;

final class PixelforgeClient
{
    /** Pixelforge rejects unknown parameters with 422, so we only ever send these. */
    private const CREATE_PARAMS = ['prompt', 'size', 'quality', 'reference_images', 'metadata'];

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> the generation object
     */
    public function createGeneration(array $params, string $idempotencyKey): array
    {
        $params = Arr::only($params, self::CREATE_PARAMS);

        return $this->send(fn () => $this->http()
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->post('generations', $params));
    }

    /** @return array<string, mixed> the generation object */
    public function getGeneration(string $id): array
    {
        return $this->send(fn () => $this->http()->get('generations/'.rawurlencode($id)));
    }

    /**
     * One page of the account's generations, newest first.
     *
     * @return array{data?: list<array<string, mixed>>, has_more?: bool, next_cursor?: string|null}
     */
    public function listGenerations(?string $cursor = null, int $limit = 100): array
    {
        return $this->send(fn () => $this->http()->get('generations', array_filter([
            'limit' => $limit,
            'cursor' => $cursor,
        ], fn ($value) => $value !== null)));
    }

    /** @return array<string, mixed> */
    public function usage(string $startDate, string $endDate): array
    {
        return $this->send(fn () => $this->http()->get('usage', [
            'start_date' => $startDate,
            'end_date' => $endDate,
        ]));
    }

    /** @return array<string, mixed> */
    public function pricing(): array
    {
        return $this->send(fn () => $this->http()->get('pricing'));
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->baseUrl, '/').'/')
            ->withToken($this->apiKey)
            ->acceptJson()
            ->asJson()
            ->connectTimeout(5)
            ->timeout(10);
    }

    /**
     * @param  Closure(): Response  $request
     * @return array<string, mixed>
     */
    private function send(Closure $request): array
    {
        try {
            $response = $request();
        } catch (ConnectionException $e) {
            throw PixelforgeException::connection($e);
        }

        if (! $response->successful()) {
            throw PixelforgeException::fromResponse($response);
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new PixelforgeException($response->status(), 'invalid_response', 'Pixelforge returned a non-JSON body.');
        }

        return $json;
    }
}
