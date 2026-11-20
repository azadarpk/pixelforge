<?php

use App\Enums\GenerationStatus;
use App\Enums\LedgerType;
use App\Models\Generation;
use App\Models\LedgerEntry;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\WebhookSignature;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

beforeEach(function () {
    config(['services.pixelforge.webhook_secret' => TEST_WEBHOOK_SECRET]);
    $this->generation = Generation::factory()->queued()->create(['pixelforge_id' => 'gen_test123']);
});

function chargeCount(): int
{
    return LedgerEntry::query()->where('type', LedgerType::Charge)->count();
}

it('applies a valid webhook', function () {
    signedWebhook(webhookEvent('generation.processing', pixelforgeObject(['status' => 'processing'])))
        ->assertNoContent();

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Processing)
        ->and(WebhookEvent::count())->toBe(1);
});

it('rejects a bad signature', function () {
    signedWebhook(webhookEvent('generation.succeeded', succeededObject()), 'whsec_wrong')
        ->assertStatus(400);

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Queued)
        ->and(WebhookEvent::count())->toBe(0);
});

it('rejects a stale timestamp', function () {
    signedWebhook(webhookEvent('generation.succeeded', succeededObject()), TEST_WEBHOOK_SECRET, time() - 301)
        ->assertStatus(400);

    expect(WebhookEvent::count())->toBe(0);
});

it('rejects a missing signature header', function () {
    $this->postJson('/webhooks/pixelforge', webhookEvent('generation.succeeded', succeededObject()))
        ->assertStatus(400);
});

it('rejects a body that was changed after signing', function () {
    $body = json_encode(webhookEvent('generation.processing', pixelforgeObject(['status' => 'processing'])));
    $header = (new WebhookSignature(TEST_WEBHOOK_SECRET))->sign($body, time());

    $this->call('POST', '/webhooks/pixelforge', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_PIXELFORGE_SIGNATURE' => $header,
    ], str_replace('processing', 'succeeded', $body))->assertStatus(400);
});

it('processes the same event only once', function () {
    $event = webhookEvent('generation.succeeded', succeededObject(), 'evt_same');

    signedWebhook($event)->assertNoContent();
    signedWebhook($event)->assertOk();

    expect(WebhookEvent::count())->toBe(1)
        ->and(chargeCount())->toBe(1);
    assertBalanceMatchesLedger($this->generation->user);
});

it('charges once for two different succeeded events', function () {
    // [duplicate]: Pixelforge can send the same state change under two event ids
    signedWebhook(webhookEvent('generation.succeeded', succeededObject(), 'evt_a'))->assertNoContent();
    signedWebhook(webhookEvent('generation.succeeded', succeededObject(), 'evt_b'))->assertNoContent();

    expect(WebhookEvent::count())->toBe(2)
        ->and(chargeCount())->toBe(1)
        ->and($this->generation->fresh()->charge_nano)->toBe(211350000);

    assertBalanceMatchesLedger($this->generation->user);
});

it('stays succeeded when processing arrives late', function () {
    signedWebhook(webhookEvent('generation.succeeded', succeededObject(), 'evt_2'))->assertNoContent();
    signedWebhook(webhookEvent('generation.processing', pixelforgeObject(['status' => 'processing']), 'evt_1'))->assertNoContent();

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and(chargeCount())->toBe(1);
    assertBalanceMatchesLedger($this->generation->user);
});

it('matches by metadata.local_id when the create request has not returned yet', function () {
    $submitting = Generation::factory()->create(['status' => GenerationStatus::Submitting]);

    signedWebhook(webhookEvent('generation.succeeded', succeededObject([
        'id' => 'gen_early',
        'metadata' => ['local_id' => $submitting->uuid, 'user_id' => (string) $submitting->user_id],
    ])))->assertNoContent();

    $submitting->refresh();
    expect($submitting->pixelforge_id)->toBe('gen_early')
        ->and($submitting->status)->toBe(GenerationStatus::Succeeded)
        ->and($submitting->charge_nano)->toBe(211350000);
    assertBalanceMatchesLedger($submitting->user);
});

it('answers ping and stores nothing', function () {
    signedWebhook(['id' => 'evt_ping', 'object' => 'event', 'type' => 'ping', 'created_at' => '2026-11-20T10:00:00Z', 'data' => []])
        ->assertNoContent();

    expect(WebhookEvent::count())->toBe(0);
});

it('acknowledges events for unknown generations', function () {
    signedWebhook(webhookEvent('generation.succeeded', succeededObject(['id' => 'gen_nope'])))->assertOk();

    expect(chargeCount())->toBe(0);
});

it('returns 500 and rolls back the event when processing fails', function () {
    // An unknown status makes the enum cast throw inside the transaction.
    signedWebhook(webhookEvent('generation.processing', pixelforgeObject(['status' => 'exploded']), 'evt_bad'))
        ->assertStatus(500);

    // The event row rolled back too, so Pixelforge's retry will be processed.
    expect(WebhookEvent::count())->toBe(0);
});

it('refuses to charge $0 for a succeeded event without usage or rates', function (array $overrides) {
    signedWebhook(webhookEvent('generation.succeeded', succeededObject($overrides), 'evt_incomplete'))
        ->assertStatus(500);

    // Nothing recorded, so Pixelforge's redelivery is processed in full.
    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Queued)
        ->and($this->generation->fresh()->charge_nano)->toBeNull()
        ->and(chargeCount())->toBe(0)
        ->and(WebhookEvent::count())->toBe(0);
    assertBalanceMatchesLedger($this->generation->user);
})->with([
    'usage missing' => [['usage' => null]],
    'a token type missing' => [['usage' => ['input_text_tokens' => 41, 'output_tokens' => 3300, 'reasoning_tokens' => 2950]]],
    'rates missing' => [['rates' => ['input_text_tokens' => '5.00']]],
]);

it('keeps webhook event ids unique in the database itself', function () {
    $row = ['event_id' => 'evt_dup', 'type' => 'generation.succeeded', 'payload' => '{}', 'received_at' => now()];
    DB::table('webhook_events')->insert($row);

    expect(fn () => DB::table('webhook_events')->insert($row))->toThrow(QueryException::class);
});

it('does not require CSRF or authentication', function () {
    $this->assertGuest();
    signedWebhook(webhookEvent('generation.processing', pixelforgeObject(['status' => 'processing'])))->assertNoContent();
});
