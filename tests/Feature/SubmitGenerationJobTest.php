<?php

use App\Actions\ApplyGenerationSnapshot;
use App\Enums\ErrorSource;
use App\Enums\GenerationStatus;
use App\Enums\LedgerType;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
use App\Models\LedgerEntry;
use App\Services\Billing\Ledger;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

beforeEach(function () {
    config(['services.pixelforge.base_url' => 'https://pixelforge.test/v1']);
    $this->generation = Generation::factory()->create([
        'status' => GenerationStatus::Submitting,
        'reference_images' => ['https://example.test/a.png'],
    ]);
});

/** Runs the job like a worker would and returns the mocked queue job (to inspect release()). */
function runSubmitJob(Generation $generation): Job
{
    $queueJob = Mockery::spy(Job::class);
    $job = new SubmitGenerationToPixelforge($generation);
    $job->setJob($queueJob);
    app()->call([$job, 'handle']);

    return $queueJob;
}

function pixelforgeError(string $code, int $status, array $headers = [])
{
    return Http::response(['error' => ['type' => 'error', 'code' => $code, 'message' => $code]], $status, $headers);
}

it('submits with the uuid as idempotency key and metadata, then applies the snapshot', function () {
    Http::fake(['pixelforge.test/*' => Http::response(pixelforgeObject(['id' => 'gen_new']), 202)]);

    runSubmitJob($this->generation);

    $g = $this->generation->fresh();
    expect($g->status)->toBe(GenerationStatus::Queued)
        ->and($g->pixelforge_id)->toBe('gen_new')
        ->and($g->submitted_at)->not->toBeNull()
        ->and($g->rates)->toBe(pixelforgePricing()['rates']);

    Http::assertSent(fn (Request $r) => $r->header('Idempotency-Key') === [$g->uuid]
        && $r['metadata'] === ['local_id' => $g->uuid, 'user_id' => (string) $g->user_id]
        && $r['reference_images'] === ['https://example.test/a.png']
        && $r['prompt'] === 'a lighthouse at dawn');
});

it('releases with a delay on 503 overloaded and keeps the same key', function () {
    Http::fake(['pixelforge.test/*' => pixelforgeError('overloaded', 503, ['Retry-After' => '2'])]);

    $queueJob = runSubmitJob($this->generation);

    $queueJob->shouldHaveReceived('release')->once()->withArgs(fn (int $delay) => $delay >= 2 && $delay <= 4);
    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Submitting)
        ->and($this->generation->fresh()->submit_attempts)->toBe(1);
});

it('waits for a free slot on a concurrency limit without using up attempts', function () {
    Http::fake(['pixelforge.test/*' => pixelforgeError('concurrency_limit_exceeded', 429, ['Retry-After' => '5'])]);

    $queueJob = runSubmitJob($this->generation);

    $queueJob->shouldHaveReceived('release')->once()->withArgs(fn (int $delay) => $delay >= 5 && $delay <= 7);
    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Submitting)
        ->and($this->generation->fresh()->submit_attempts)->toBe(0);
});

it('gives up on concurrency after the slot wait budget', function () {
    Http::fake(['pixelforge.test/*' => pixelforgeError('concurrency_limit_exceeded', 429, ['Retry-After' => '5'])]);
    $this->generation->forceFill(['created_at' => now()->subMinutes(11)])->save();

    $queueJob = runSubmitJob($this->generation);

    $queueJob->shouldNotHaveReceived('release');
    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Failed);
});

it('fails a content policy violation immediately and charges nothing', function () {
    Http::fake(['pixelforge.test/*' => pixelforgeError('content_policy_violation', 400)]);

    $queueJob = runSubmitJob($this->generation);

    $g = $this->generation->fresh();
    $queueJob->shouldNotHaveReceived('release');
    expect($g->status)->toBe(GenerationStatus::Failed)
        ->and($g->error_source)->toBe(ErrorSource::Submission)
        ->and($g->error_message)->toBe('Your prompt was rejected by the content policy. You were not charged.')
        ->and($g->charge_nano)->toBe(0)
        ->and(LedgerEntry::count())->toBe(0);
});

it('fails the daily limit with a clear message', function () {
    Http::fake(['pixelforge.test/*' => pixelforgeError('daily_limit_exceeded', 429, ['Retry-After' => '3600'])]);

    runSubmitJob($this->generation);

    expect($this->generation->fresh()->error_message)->toBe('Daily generation limit reached. Try again tomorrow (UTC). You were not charged.');
});

it('gives up after the attempt cap', function () {
    Http::fake(['pixelforge.test/*' => pixelforgeError('overloaded', 503, ['Retry-After' => '2'])]);
    $this->generation->forceFill(['submit_attempts' => SubmitGenerationToPixelforge::MAX_ATTEMPTS - 1])->save();

    $queueJob = runSubmitJob($this->generation);

    $g = $this->generation->fresh();
    $queueJob->shouldNotHaveReceived('release');
    expect($g->status)->toBe(GenerationStatus::Failed)
        ->and($g->error_message)->toContain('overloaded')
        ->and($g->error_message)->toContain('You were not charged');
});

it('retries a timeout with the same idempotency key', function () {
    Http::fake(['pixelforge.test/*' => Http::sequence()
        ->pushFailedConnection()
        ->push(pixelforgeObject(['id' => 'gen_after_timeout']), 202, ['Idempotent-Replayed' => 'true'])]);

    runSubmitJob($this->generation)->shouldHaveReceived('release')->once();
    runSubmitJob($this->generation);

    $keys = [];
    Http::recorded(function (Request $r) use (&$keys) {
        $keys[] = $r->header('Idempotency-Key')[0];
    });

    expect($keys)->toBe([$this->generation->uuid, $this->generation->uuid])
        ->and($this->generation->fresh()->pixelforge_id)->toBe('gen_after_timeout');
});

it('charges once when a replay returns an already succeeded generation', function () {
    Http::fake(['pixelforge.test/*' => Http::response(succeededObject(), 202, ['Idempotent-Replayed' => 'true'])]);

    runSubmitJob($this->generation);

    // A webhook for the same success arrives too.
    app(ApplyGenerationSnapshot::class)->handle($this->generation, succeededObject());

    $g = $this->generation->fresh();
    expect($g->status)->toBe(GenerationStatus::Succeeded)
        ->and($g->charge_nano)->toBe(211350000)
        ->and(LedgerEntry::query()->where('type', LedgerType::Charge)->count())->toBe(1);
});

it('does nothing if the generation is no longer submitting', function () {
    Http::fake();
    $this->generation->forceFill(['status' => GenerationStatus::Queued, 'pixelforge_id' => 'gen_x'])->save();

    runSubmitJob($this->generation);

    Http::assertNothingSent();
});

it('fails and logs immediately on errors that mean a bug or a bad key', function (string $code, int $status, string $level) {
    Log::spy();
    Http::fake(['pixelforge.test/*' => pixelforgeError($code, $status)]);

    $queueJob = runSubmitJob($this->generation);

    $g = $this->generation->fresh();
    $queueJob->shouldNotHaveReceived('release');
    Http::assertSentCount(1);
    Log::shouldHaveReceived($level)->once();
    expect($g->status)->toBe(GenerationStatus::Failed)
        ->and($g->error_source)->toBe(ErrorSource::Submission)
        ->and($g->error_code)->toBe($code)
        ->and($g->error_message)->toContain('You were not charged')
        ->and($g->charge_nano)->toBe(0);
})->with([
    'validation_failed' => ['validation_failed', 422, 'error'],
    'idempotency_key_reused' => ['idempotency_key_reused', 409, 'error'],
    'invalid_api_key' => ['invalid_api_key', 401, 'critical'],
]);

it('honours Retry-After on a rate limit', function () {
    Http::fake(['pixelforge.test/*' => pixelforgeError('rate_limit_exceeded', 429, ['Retry-After' => '7'])]);

    $queueJob = runSubmitJob($this->generation);

    $queueJob->shouldHaveReceived('release')->once()->withArgs(fn (int $delay) => $delay >= 7 && $delay <= 9);
    expect($this->generation->fresh()->status)->toBe(GenerationStatus::Submitting)
        ->and($this->generation->fresh()->submit_attempts)->toBe(1);
});

it('fails the generation and returns the reservation when the queue gives up on the job', function () {
    $ledger = app(Ledger::class);
    $ledger->purchase($this->generation->user, 1_000_000_000);
    $ledger->reserve($this->generation, 86_287_500);

    (new SubmitGenerationToPixelforge($this->generation))->failed(new RuntimeException('worker died'));

    $g = $this->generation->fresh();
    expect($g->status)->toBe(GenerationStatus::Failed)
        ->and($g->error_code)->toBe('submission_error')
        ->and($g->error_message)->toContain('You were not charged')
        ->and($g->charge_nano)->toBe(0)
        ->and($g->user->fresh()->balance_nano)->toBe(1_000_000_000);
    assertBalanceMatchesLedger($g->user);
});

it('backs off on unexpected exceptions and gives up after three', function () {
    config(['queue.default' => 'database']);
    // A response we can't apply: every attempt throws after the request was sent.
    Http::fake(['pixelforge.test/*' => Http::response(pixelforgeObject(['status' => 'bogus']), 202)]);
    SubmitGenerationToPixelforge::dispatch($this->generation);

    $this->artisan('queue:work', ['--once' => true]);
    expect(DB::table('jobs')->value('available_at'))->toBeGreaterThanOrEqual(now()->addSeconds(10)->getTimestamp());

    // Not available yet: running the worker again must not re-send the request.
    $this->artisan('queue:work', ['--once' => true]);
    Http::assertSentCount(1);

    $this->travel(11)->seconds();
    $this->artisan('queue:work', ['--once' => true]);
    expect(DB::table('jobs')->value('available_at'))->toBeGreaterThanOrEqual(now()->addSeconds(30)->getTimestamp());

    $this->travel(31)->seconds();
    $this->artisan('queue:work', ['--once' => true]);

    Http::assertSentCount(3);
    expect(DB::table('jobs')->count())->toBe(0)
        ->and(DB::table('failed_jobs')->count())->toBe(1)
        ->and($this->generation->fresh()->status)->toBe(GenerationStatus::Failed)
        ->and($this->generation->fresh()->error_code)->toBe('submission_error');
});
