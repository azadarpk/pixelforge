<?php

use App\Enums\GenerationStatus;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
use App\Models\User;
use App\Services\Billing\Ledger;
use App\Services\Pricing\PricingCatalog;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config(['services.pixelforge.base_url' => 'https://pixelforge.test/v1']);
    Cache::put(PricingCatalog::CACHE_KEY, pixelforgePricing(), 600);
    $this->user = User::factory()->create();
    app(Ledger::class)->purchase($this->user, 1_000_000_000); // $1.00
    $this->user->refresh();
});

function validInput(array $overrides = []): array
{
    return array_replace([
        'prompt' => str_repeat('a', 400),
        'size' => '1536x1024',
        'quality' => 'high',
        'reference_images' => ['https://example.test/1.png', 'https://example.test/2.png'],
    ], $overrides);
}

it('estimates the worked example on the server', function () {
    $this->actingAs($this->user)
        ->postJson('/generations/estimate', validInput())
        ->assertOk()
        // Rounded outwards: "at most" is never below the real maximum of $0.467343750.
        ->assertJsonPath('price.min', '$0.3577')
        ->assertJsonPath('price.max', '$0.4674')
        ->assertJsonPath('price.exact', '$0.357781250 – $0.467343750')
        ->assertJsonPath('breakdown.0.tokens', '85 – 115')
        ->assertJsonPath('breakdown.1.tokens', '1,530')
        ->assertJsonPath('can_afford', true);
});

it('validates like Pixelforge does', function (array $input, string $field) {
    $this->actingAs($this->user)
        ->postJson('/generations/estimate', validInput($input))
        ->assertUnprocessable()
        ->assertJsonValidationErrors($field);
})->with([
    'empty prompt' => [['prompt' => ''], 'prompt'],
    'prompt over 4000 characters' => [['prompt' => str_repeat('a', 4001)], 'prompt'],
    'unknown size' => [['size' => '512x512'], 'size'],
    'unknown quality' => [['quality' => 'ultra'], 'quality'],
    'five references' => [['reference_images' => array_fill(0, 5, 'https://example.test/x.png')], 'reference_images'],
    'non-http reference' => [['reference_images' => ['ftp://example.test/x.png']], 'reference_images.0'],
]);

it('accepts 4000 multibyte characters', function () {
    $this->actingAs($this->user)
        ->postJson('/generations/estimate', validInput(['prompt' => str_repeat('é', 4000)]))
        ->assertOk();
});

it('creates the generation as submitting and dispatches the submit job', function () {
    Queue::fake();

    $this->actingAs($this->user)
        ->post('/generations', validInput())
        ->assertRedirect('/generations');

    $g = Generation::sole();
    expect($g->status)->toBe(GenerationStatus::Submitting)
        ->and($g->user_id)->toBe($this->user->id)
        ->and($g->uuid)->toBeString()
        ->and($g->estimated_cost_max_nano)->toBe(373875000)
        ->and($g->estimated_charge_max_nano)->toBe(467343750)
        ->and($g->reference_images)->toHaveCount(2);

    Queue::assertPushed(SubmitGenerationToPixelforge::class, fn ($job) => $job->generation->is($g));
});

it('only shows users their own generations', function () {
    Generation::factory()->succeeded()->for($this->user)->create(['prompt' => 'mine']);
    Generation::factory()->succeeded()->create(['prompt' => 'someone else']);

    $this->actingAs($this->user)
        ->get('/generations')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Generations/Index')
            ->has('generations.data', 1)
            ->where('generations.data.0.prompt', 'mine')
            ->where('generations.data.0.charge.display', '$0.0707')
            ->where('generations.data.0.charge.exact', '$0.070656250'));
});

it('shows failed generations as not charged and submitting as queued', function () {
    Generation::factory()->failed()->for($this->user)->create();
    Generation::factory()->for($this->user)->create(['status' => GenerationStatus::Submitting]);

    $this->actingAs($this->user)
        ->get('/generations')
        ->assertInertia(fn (Assert $page) => $page
            ->where('generations.data.0.status_label', 'Queued')
            ->where('generations.data.0.status_hint', 'Waiting for a free slot at Pixelforge')
            ->where('generations.data.0.is_final', false)
            ->where('generations.data.1.charge.display', '$0.00 — not charged')
            ->where('generations.data.1.is_final', true));
});

it('flags expired images instead of linking to them', function () {
    Generation::factory()->succeeded()->for($this->user)->create(['image_url_expires_at' => now()->subMinute()]);

    $this->actingAs($this->user)
        ->get('/generations')
        ->assertInertia(fn (Assert $page) => $page
            ->where('generations.data.0.image_expired', true)
            ->where('generations.data.0.image_url', null));
});

it('requires authentication', function () {
    $this->get('/generations')->assertRedirect('/login');
    $this->postJson('/generations/estimate', validInput())->assertUnauthorized();
});

it('falls back to the last known pricing when Pixelforge is down', function () {
    Cache::forget(PricingCatalog::CACHE_KEY);
    Cache::forever(PricingCatalog::LAST_GOOD_KEY, pixelforgePricing());
    Http::fake(['pixelforge.test/v1/pricing' => Http::response('down', 503)]);

    $this->actingAs($this->user)
        ->postJson('/generations/estimate', validInput())
        ->assertOk()
        ->assertJsonPath('price.max', '$0.4674');
});

it('says so when pricing is unavailable instead of guessing', function () {
    Queue::fake();
    Cache::flush();
    Http::fake(['pixelforge.test/v1/pricing' => Http::response('down', 503)]);

    $this->actingAs($this->user)
        ->postJson('/generations/estimate', validInput())
        ->assertStatus(503)
        ->assertJsonPath('message', fn (string $m) => str_contains($m, 'you were not charged'));

    $this->actingAs($this->user)->from('/generations/create')
        ->post('/generations', validInput())
        ->assertRedirect('/generations/create');

    expect(Generation::count())->toBe(0);
    Queue::assertNothingPushed();
});
