<?php

use App\Models\User;
use App\Services\Pixelforge\WebhookSignature;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;

const TEST_WEBHOOK_SECRET = 'whsec_test_secret';

/** The real /v1/pricing response, so tests never depend on the network. */
function pixelforgePricing(): array
{
    return [
        'object' => 'pricing',
        'currency' => 'usd',
        'unit' => 'per_1m_tokens',
        'rates' => [
            'input_text_tokens' => '5.00',
            'input_image_tokens' => '10.00',
            'output_tokens' => '40.00',
            'reasoning_tokens' => '12.50',
        ],
        'tokens' => [
            'characters_per_text_token' => 4,
            'text_token_variance' => 0.15,
            'per_reference_image' => 765,
            'output' => [
                'low' => ['1024x1024' => 280, '1536x1024' => 420, '1024x1536' => 420],
                'medium' => ['1024x1024' => 1100, '1536x1024' => 1650, '1024x1536' => 1650],
                'high' => ['1024x1024' => 4300, '1536x1024' => 6450, '1024x1536' => 6450],
            ],
            'reasoning' => [
                'low' => ['min' => 0, 'max' => 500],
                'medium' => ['min' => 200, 'max' => 2000],
                'high' => ['min' => 1000, 'max' => 8000],
            ],
        ],
    ];
}

/** A Pixelforge generation object, as returned by the API and inside webhooks. */
function pixelforgeObject(array $overrides = []): array
{
    return array_replace([
        'id' => 'gen_test123',
        'object' => 'generation',
        'status' => 'queued',
        'prompt' => 'a lighthouse at dawn',
        'size' => '1024x1024',
        'quality' => 'medium',
        'reference_images' => [],
        'metadata' => ['local_id' => 'unknown'],
        'image_url' => null,
        'image_url_expires_at' => null,
        'usage' => null,
        'rates' => pixelforgePricing()['rates'],
        'error' => null,
        'created_at' => '2026-11-20T10:00:00Z',
        'started_at' => null,
        'completed_at' => null,
    ], $overrides);
}

/** A succeeded object with the docs' usage example: provider cost 169,080,000 nano. */
function succeededObject(array $overrides = []): array
{
    return pixelforgeObject(array_replace([
        'status' => 'succeeded',
        'image_url' => 'https://images.example.test/gen_test123.png',
        'image_url_expires_at' => '2026-11-21T10:00:30Z',
        'usage' => [
            'input_text_tokens' => 41,
            'input_image_tokens' => 0,
            'output_tokens' => 3300,
            'reasoning_tokens' => 2950,
            'total_tokens' => 6291,
        ],
        'started_at' => '2026-11-20T10:00:05Z',
        'completed_at' => '2026-11-20T10:00:30Z',
    ], $overrides));
}

function webhookEvent(string $type, array $object, string $eventId = 'evt_1'): array
{
    return [
        'id' => $eventId,
        'object' => 'event',
        'type' => $type,
        'created_at' => '2026-11-20T10:00:30Z',
        'data' => ['object' => $object],
    ];
}

/** Posts a webhook signed exactly the way Pixelforge signs it. */
function signedWebhook(array $payload, string $secret = TEST_WEBHOOK_SECRET, ?int $timestamp = null): TestResponse
{
    $body = json_encode($payload);
    $header = (new WebhookSignature($secret))->sign($body, $timestamp ?? time());

    return test()->call('POST', '/webhooks/pixelforge', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_PIXELFORGE_SIGNATURE' => $header,
        'HTTP_PIXELFORGE_EVENT_ID' => $payload['id'] ?? '',
        'HTTP_PIXELFORGE_DELIVERY_ATTEMPT' => '1',
    ], $body);
}

/** The core billing invariant: the cached balance always equals the ledger. */
function assertBalanceMatchesLedger(User $user): void
{
    $sum = (int) DB::table('ledger_entries')->where('user_id', $user->id)->sum('amount_nano');

    expect($user->fresh()->balance_nano)->toBe($sum);
}
