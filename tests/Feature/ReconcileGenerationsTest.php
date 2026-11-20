<?php

use App\Enums\ErrorSource;
use App\Enums\GenerationStatus;
use App\Enums\LedgerType;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
use App\Models\LedgerEntry;
use App\Services\Billing\Ledger;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    config(['services.pixelforge.base_url' => 'https://pixelforge.test/v1']);
    Queue::fake();
});

function makeStale(Generation $g, int $minutes = 3): Generation
{
    Generation::query()->whereKey($g->id)->update(['updated_at' => now()->subMinutes($minutes)]);

    return $g->fresh();
}

it('polls stale processing generations and applies the result', function () {
    $g = makeStale(Generation::factory()->processing()->create(['pixelforge_id' => 'gen_stale']));
    Http::fake(['pixelforge.test/v1/generations/gen_stale' => Http::response(succeededObject(['id' => 'gen_stale']))]);

    $this->artisan('generations:reconcile')->assertSuccessful();

    expect($g->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and($g->fresh()->charge_nano)->toBe(211350000);
});

it('leaves recently updated generations alone', function () {
    Generation::factory()->processing()->create();
    Http::fake();

    $this->artisan('generations:reconcile')->assertSuccessful();

    Http::assertNothingSent();
});

it('re-dispatches stuck submissions', function () {
    $stuck = makeStale(Generation::factory()->create(['status' => GenerationStatus::Submitting]));
    Generation::factory()->create(['status' => GenerationStatus::Submitting]); // fresh: job still in flight

    $this->artisan('generations:reconcile')->assertSuccessful();

    Queue::assertPushed(SubmitGenerationToPixelforge::class, 1);
    Queue::assertPushed(fn (SubmitGenerationToPixelforge $job) => $job->generation->is($stuck));
});

it('makes at most 20 calls per run', function () {
    Generation::factory()->count(25)->processing()->create()->each(fn ($g) => makeStale($g));
    Http::fake(['pixelforge.test/*' => Http::response(pixelforgeObject(['status' => 'processing']))]);

    $this->artisan('generations:reconcile')->assertSuccessful();

    Http::assertSentCount(20);
});

it('stops when rate limited', function () {
    Generation::factory()->count(3)->processing()->create()->each(fn ($g) => makeStale($g));
    Http::fake(['pixelforge.test/*' => Http::response(['error' => ['code' => 'rate_limit_exceeded', 'message' => 'slow down']], 429, ['Retry-After' => '10'])]);

    $this->artisan('generations:reconcile')->assertSuccessful();

    Http::assertSentCount(1);
});

/** We gave up submitting without ever learning a Pixelforge id. */
function abandonedSubmission(string $errorCode = 'connection_error', array $overrides = []): Generation
{
    return Generation::factory()->create(array_replace([
        'status' => GenerationStatus::Failed,
        'error_source' => ErrorSource::Submission,
        'error_code' => $errorCode,
        'error_message' => "We couldn't reach Pixelforge. Please try again. You were not charged.",
        'provider_cost_nano' => 0,
        'charge_nano' => 0,
        'completed_at' => now(),
    ], $overrides));
}

function generationsPage(array $objects, bool $hasMore = false): array
{
    return ['object' => 'list', 'data' => $objects, 'has_more' => $hasMore, 'next_cursor' => $hasMore ? 'cur_next' : null];
}

it('finds a generation Pixelforge created after we gave up submitting, and charges it', function () {
    $g = abandonedSubmission();
    $user = $g->user;
    app(Ledger::class)->purchase($user, 1_000_000_000);
    Http::fake(['pixelforge.test/v1/generations*' => Http::response(generationsPage([
        pixelforgeObject(['id' => 'gen_someone_else', 'metadata' => ['local_id' => 'other']]),
        succeededObject(['id' => 'gen_rescued', 'metadata' => ['local_id' => $g->uuid]]),
    ]))]);

    $this->artisan('generations:reconcile')->assertSuccessful();

    $g->refresh();
    expect($g->status)->toBe(GenerationStatus::Succeeded)
        ->and($g->pixelforge_id)->toBe('gen_rescued')
        ->and($g->error_source)->toBeNull()
        ->and($g->charge_nano)->toBe(211350000)
        ->and(LedgerEntry::query()->where('generation_id', $g->id)->where('type', LedgerType::Charge)->count())->toBe(1)
        ->and($user->fresh()->balance_nano)->toBe(1_000_000_000 - 211350000);
    assertBalanceMatchesLedger($user);
});

it('does not search for submissions Pixelforge definitely rejected', function (string $code) {
    abandonedSubmission($code);
    Http::fake();

    $this->artisan('generations:reconcile')->assertSuccessful();

    Http::assertNothingSent();
})->with(['content_policy_violation', 'daily_limit_exceeded', 'validation_failed', 'idempotency_key_reused', 'invalid_api_key']);

it('stops searching after the rescue window', function () {
    abandonedSubmission(overrides: ['completed_at' => now()->subHours(3)]);
    Http::fake();

    $this->artisan('generations:reconcile')->assertSuccessful();

    Http::assertNothingSent();
});

it('stops paging once it reaches generations older than the abandoned one', function () {
    abandonedSubmission();
    Http::fake(['pixelforge.test/v1/generations*' => Http::response(generationsPage(
        [pixelforgeObject(['created_at' => now()->subHour()->toIso8601String()])],
        hasMore: true,
    ))]);

    $this->artisan('generations:reconcile')->assertSuccessful();

    Http::assertSentCount(1);
});

it('reads at most three pages per run', function () {
    abandonedSubmission(overrides: ['created_at' => now()->subMinutes(10)]);
    Http::fake(['pixelforge.test/v1/generations*' => Http::response(generationsPage(
        [pixelforgeObject(['created_at' => now()->toIso8601String()])],
        hasMore: true,
    ))]);

    $this->artisan('generations:reconcile')->assertSuccessful();

    Http::assertSentCount(3);
    Http::assertSent(fn ($request) => str_contains($request->url(), 'cursor=cur_next'));
});
