<?php

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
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
