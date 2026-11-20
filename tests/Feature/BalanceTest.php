<?php

use App\Actions\ApplyGenerationSnapshot;
use App\Actions\CreateGeneration;
use App\Enums\GenerationStatus;
use App\Enums\LedgerType;
use App\Models\Generation;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Services\Billing\InsufficientBalanceException;
use App\Services\Billing\Ledger;
use App\Services\Pricing\PricingCatalog;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    Cache::put(PricingCatalog::CACHE_KEY, pixelforgePricing(), 600);
    $this->user = User::factory()->create();
    $this->ledger = app(Ledger::class);
    $this->apply = app(ApplyGenerationSnapshot::class);
});

/** medium 1024x1024, 20-char prompt: max charge 86,287,500 nano (see GenerationFactory) */
function createMedium(User $user): Generation
{
    return app(CreateGeneration::class)->handle($user, [
        'prompt' => 'a lighthouse at dawn',
        'size' => '1024x1024',
        'quality' => 'medium',
        'reference_images' => [],
    ]);
}

it('blocks a generation the balance cannot cover', function () {
    $this->ledger->purchase($this->user, 86_287_499); // one nanodollar short of the maximum

    expect(fn () => createMedium($this->user))->toThrow(InsufficientBalanceException::class);

    expect(Generation::count())->toBe(0)
        ->and($this->user->fresh()->balance_nano)->toBe(86_287_499);
    Queue::assertNothingPushed();
    assertBalanceMatchesLedger($this->user);
});

it('blocks it over HTTP with a clear message', function () {
    $this->actingAs($this->user)->from('/generations/create')
        ->post('/generations', ['prompt' => 'a lighthouse at dawn', 'size' => '1024x1024', 'quality' => 'medium', 'reference_images' => []])
        ->assertRedirect('/generations/create')
        ->assertSessionHasErrors(['balance' => 'This generation can cost up to $0.0863 but your balance is $0.0000. Buy credits to continue.']);

    $this->actingAs($this->user)
        ->postJson('/generations/estimate', ['prompt' => 'a lighthouse at dawn', 'size' => '1024x1024', 'quality' => 'medium', 'reference_images' => []])
        ->assertJsonPath('can_afford', false);
});

it('settles a reservation to the exact charge on success', function () {
    $this->ledger->purchase($this->user, 1_000_000_000);
    $g = createMedium($this->user);

    // 5 text + 1,100 output + 1,000 reasoning → provider 56,525,000 → charge 70,656,250
    $this->apply->handle($g, succeededObject([
        'usage' => ['input_text_tokens' => 5, 'input_image_tokens' => 0, 'output_tokens' => 1100, 'reasoning_tokens' => 1000],
    ]));

    expect($g->fresh()->charge_nano)->toBe(70_656_250)
        ->and($this->user->fresh()->balance_nano)->toBe(1_000_000_000 - 70_656_250)
        ->and(LedgerEntry::where('generation_id', $g->id)->orderBy('id')->pluck('amount_nano', 'type')->all())->toBe([
            'reservation' => -86_287_500,
            'reservation_release' => 86_287_500,
            'charge' => -70_656_250,
        ]);
    assertBalanceMatchesLedger($this->user);
});

it('returns the whole reservation when Pixelforge fails the generation', function () {
    $this->ledger->purchase($this->user, 1_000_000_000);
    $g = createMedium($this->user);

    $this->apply->handle($g, pixelforgeObject(['status' => 'failed', 'error' => ['code' => 'generation_failed', 'message' => 'x']]));

    expect($this->user->fresh()->balance_nano)->toBe(1_000_000_000)
        ->and(LedgerEntry::where('generation_id', $g->id)->where('type', LedgerType::Charge)->exists())->toBeFalse();
    assertBalanceMatchesLedger($this->user);
});

it('returns the whole reservation when submission fails', function () {
    $this->ledger->purchase($this->user, 1_000_000_000);
    $g = createMedium($this->user);

    $this->apply->failSubmission($g, 'content_policy_violation', 'Rejected. You were not charged.');

    expect($g->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and($this->user->fresh()->balance_nano)->toBe(1_000_000_000);
    assertBalanceMatchesLedger($this->user);
});

it('keeps balance equal to the ledger through a mixed sequence', function () {
    $this->ledger->purchase($this->user, 5_000_000_000);

    $ok = createMedium($this->user);
    $failed = createMedium($this->user);
    $pending = createMedium($this->user);

    $this->apply->handle($ok, succeededObject(['id' => 'gen_ok', 'usage' => ['input_text_tokens' => 4, 'input_image_tokens' => 0, 'output_tokens' => 1100, 'reasoning_tokens' => 200]]));
    $this->apply->handle($ok, succeededObject(['id' => 'gen_ok'])); // duplicate: ignored
    $this->apply->handle($failed, pixelforgeObject(['id' => 'gen_failed', 'status' => 'failed', 'error' => ['code' => 'generation_failed', 'message' => 'x']]));
    $this->ledger->purchase($this->user, 1_000_000_000);

    // 5 + 1 − 58,150,000 (ok, at its minimum) − 86,287,500 (pending, still reserved)
    expect($this->user->fresh()->balance_nano)->toBe(6_000_000_000 - 58_150_000 - 86_287_500)
        ->and($pending->fresh()->status)->toBe(GenerationStatus::Submitting);
    assertBalanceMatchesLedger($this->user);
});

it('cannot overspend with back-to-back submissions', function () {
    // Enough for one maximum, not two. The second reservation sees the first under the user lock.
    $this->ledger->purchase($this->user, 100_000_000);

    createMedium($this->user);

    expect(fn () => createMedium($this->user))->toThrow(InsufficientBalanceException::class);
    expect(Generation::count())->toBe(1)
        ->and($this->user->fresh()->balance_nano)->toBe(100_000_000 - 86_287_500);
    assertBalanceMatchesLedger($this->user);
});

it('never writes the same ledger entry twice for a generation', function () {
    $this->ledger->purchase($this->user, 1_000_000_000);
    $g = createMedium($this->user);

    expect($this->ledger->reserve($g, 86_287_500))->toBeFalse()
        ->and($this->ledger->charge($g, 1))->toBeTrue()
        ->and($this->ledger->charge($g, 1))->toBeFalse()
        ->and($this->ledger->releaseReservation($g))->toBeTrue()
        ->and($this->ledger->releaseReservation($g))->toBeFalse();
    assertBalanceMatchesLedger($this->user);
});

it('keeps the ledger unique per generation and type in the database itself', function () {
    $this->ledger->purchase($this->user, 1_000_000_000);
    $g = createMedium($this->user);

    expect(fn () => DB::table('ledger_entries')->insert([
        'user_id' => $this->user->id,
        'generation_id' => $g->id,
        'type' => LedgerType::Reservation->value,
        'amount_nano' => -1,
        'created_at' => now(),
    ]))->toThrow(QueryException::class);
});

it('charges the actual price when Pixelforge rescues a generation we gave up on', function () {
    $this->ledger->purchase($this->user, 1_000_000_000);
    $g = createMedium($this->user);

    $this->apply->failSubmission($g, 'connection_error', "We couldn't reach Pixelforge. You were not charged.");
    expect($this->user->fresh()->balance_nano)->toBe(1_000_000_000);

    $this->apply->handle($g, succeededObject(['metadata' => ['local_id' => $g->uuid]]));

    expect($g->fresh()->status)->toBe(GenerationStatus::Succeeded)
        ->and($this->user->fresh()->balance_nano)->toBe(1_000_000_000 - 211_350_000)
        ->and(LedgerEntry::query()->where('generation_id', $g->id)->where('type', LedgerType::Charge)->value('amount_nano'))->toBe(-211_350_000);
    assertBalanceMatchesLedger($this->user);
});

it('creates no row and queues no job when the reservation fails', function () {
    // The job is dispatched after the transaction commits, so a rolled-back row never gets one.
    expect(fn () => createMedium($this->user))->toThrow(InsufficientBalanceException::class);

    expect(Generation::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('sells fixed credit packs only', function () {
    $this->actingAs($this->user)->post('/credits', ['pack' => '5'])->assertRedirect();
    $this->actingAs($this->user)->post('/credits', ['pack' => '7'])->assertSessionHasErrors('pack');

    expect($this->user->fresh()->balance_nano)->toBe(5_000_000_000);
    assertBalanceMatchesLedger($this->user);
});
