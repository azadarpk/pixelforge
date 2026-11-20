<?php

use App\Actions\ApplyGenerationSnapshot;
use App\Enums\ErrorSource;
use App\Enums\GenerationStatus;
use App\Enums\LedgerType;
use App\Models\Generation;
use App\Models\LedgerEntry;

beforeEach(function () {
    $this->apply = app(ApplyGenerationSnapshot::class);
    $this->generation = Generation::factory()->create(['status' => GenerationStatus::Submitting]);
});

function charges(Generation $g): int
{
    return LedgerEntry::query()->where('generation_id', $g->id)->where('type', LedgerType::Charge)->count();
}

it('moves through queued and processing to succeeded and charges once', function () {
    $this->apply->handle($this->generation, pixelforgeObject(['status' => 'queued']));
    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Queued)
        ->and($this->generation->fresh()->pixelforge_id)->toBe('gen_test123');

    $this->apply->handle($this->generation, pixelforgeObject(['status' => 'processing', 'started_at' => '2026-11-20T10:00:05Z']));
    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Processing);

    $this->apply->handle($this->generation, succeededObject());
    $g = $this->generation->fresh();

    expect($g->status)->toBe(GenerationStatus::Succeeded)
        ->and($g->provider_cost_nano)->toBe(169080000)
        ->and($g->charge_nano)->toBe(211350000)
        ->and($g->output_tokens)->toBe(3300)
        ->and($g->completed_at->toIso8601String())->toBe('2026-11-20T10:00:30+00:00')
        ->and(charges($g))->toBe(1)
        ->and(LedgerEntry::query()->where('generation_id', $g->id)->value('amount_nano'))->toBe(-211350000);

    assertBalanceMatchesLedger($g->user);
});

it('ignores a late processing snapshot after success', function () {
    $this->apply->handle($this->generation, succeededObject());
    $this->apply->handle($this->generation, pixelforgeObject(['status' => 'processing']));

    $g = $this->generation->fresh();
    expect($g->status)->toBe(GenerationStatus::Succeeded)
        ->and($g->charge_nano)->toBe(211350000)
        ->and(charges($g))->toBe(1);
});

it('charges once when succeeded is applied twice', function () {
    $this->apply->handle($this->generation, succeededObject());
    $this->apply->handle($this->generation, succeededObject());

    expect(charges($this->generation))->toBe(1);
    assertBalanceMatchesLedger($this->generation->user);
});

it('records a provider failure as free', function () {
    $this->apply->handle($this->generation, pixelforgeObject([
        'status' => 'failed',
        'error' => ['code' => 'generation_failed', 'message' => 'The model failed.'],
        'completed_at' => '2026-11-20T10:00:30Z',
    ]));

    $g = $this->generation->fresh();
    expect($g->status)->toBe(GenerationStatus::Failed)
        ->and($g->error_source)->toBe(ErrorSource::Provider)
        ->and($g->charge_nano)->toBe(0)
        ->and($g->error_message)->toContain('You were not charged')
        ->and(charges($g))->toBe(0);
});

it('lets Pixelforge override a local submission failure that has no Pixelforge id', function () {
    // e.g. the create request timed out every time, but Pixelforge had in fact created it
    $this->apply->failSubmission($this->generation, 'connection_error', 'We could not reach Pixelforge.');
    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Failed);

    $this->apply->handle($this->generation, succeededObject());

    $g = $this->generation->fresh();
    expect($g->status)->toBe(GenerationStatus::Succeeded)
        ->and($g->error_source)->toBeNull()
        ->and($g->error_message)->toBeNull()
        ->and($g->charge_nano)->toBe(211350000)
        ->and(charges($g))->toBe(1);
    assertBalanceMatchesLedger($g->user);
});

it('never overrides a provider failure', function () {
    $this->apply->handle($this->generation, pixelforgeObject(['status' => 'failed', 'error' => ['code' => 'generation_failed', 'message' => 'x']]));
    $this->apply->handle($this->generation, succeededObject());

    $g = $this->generation->fresh();
    expect($g->status)->toBe(GenerationStatus::Failed)
        ->and($g->charge_nano)->toBe(0)
        ->and(charges($g))->toBe(0);
});

it('does not let a submission failure overwrite an accepted generation', function () {
    $this->apply->handle($this->generation, pixelforgeObject(['status' => 'queued']));
    $this->apply->failSubmission($this->generation, 'overloaded', 'x');

    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Queued);
});

it('uses the generation rates, not current pricing', function () {
    $doubled = ['input_text_tokens' => '10.00', 'input_image_tokens' => '20.00', 'output_tokens' => '80.00', 'reasoning_tokens' => '25.00'];
    $this->apply->handle($this->generation, succeededObject(['rates' => $doubled]));

    expect($this->generation->fresh()->provider_cost_nano)->toBe(338160000)
        ->and($this->generation->fresh()->charge_nano)->toBe(422700000);
});
