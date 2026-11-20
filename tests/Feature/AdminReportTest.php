<?php

use App\Models\Generation;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    config(['services.pixelforge.base_url' => 'https://pixelforge.test/v1']);
    $this->travelTo('2026-11-20 12:00:00');
    $this->admin = User::factory()->create(['email' => 'admin@example.com']);
    $this->admin->forceFill(['is_admin' => true])->save();
});

/** @param list<array{0: string, 1: int, 2: string}> $days date, generations, cost_usd */
function fakeUsage(array $days): void
{
    Http::fake(['pixelforge.test/v1/usage*' => Http::response([
        'object' => 'list',
        'data' => array_map(fn ($d) => [
            'date' => $d[0], 'generations' => $d[1], 'cost_usd' => $d[2],
            'input_text_tokens' => 0, 'input_image_tokens' => 0, 'output_tokens' => 0, 'reasoning_tokens' => 0,
        ], $days),
    ])]);
}

it('is only for admins', function () {
    $this->actingAs(User::factory()->create())->get('/admin/report')->assertForbidden();
});

it('matches Pixelforge usage exactly', function () {
    // 56,525,000 nano provider cost each (factory succeeded state)
    Generation::factory()->count(2)->succeeded()->for($this->admin)->create(['completed_at' => '2026-11-19 10:00:00']);
    Generation::factory()->failed()->for($this->admin)->create(['completed_at' => '2026-11-19 11:00:00']);
    fakeUsage([['2026-11-19', 2, '0.113050000'], ['2026-11-20', 0, '0.000000000']]);

    $this->actingAs($this->admin)
        ->get('/admin/report?start=2026-11-19&end=2026-11-20')
        ->assertInertia(fn (Assert $page) => $page
            ->component('Admin/Report')
            ->has('days', 2)
            ->where('days.0.date', '2026-11-19')
            ->where('days.0.generations', 2)
            ->where('days.0.cost', '$0.113050000')
            ->where('days.0.spend', '$0.141312500')
            ->where('days.0.profit', '$0.028262500')
            ->where('days.0.reconciliation.matches', true)
            ->where('days.1.reconciliation.matches', true)
            ->where('perUser.0.user', 'admin@example.com')
            ->where('totals.generations', 2));

    Http::assertSent(fn ($r) => str_contains($r->url(), 'start_date=2026-11-19') && str_contains($r->url(), 'end_date=2026-11-20'));
});

it('flags a mismatch with the difference', function () {
    Generation::factory()->succeeded()->for($this->admin)->create(['completed_at' => '2026-11-19 10:00:00']);
    fakeUsage([['2026-11-19', 1, '0.056525001'], ['2026-11-20', 0, '0.000000000']]);

    $this->actingAs($this->admin)
        ->get('/admin/report?start=2026-11-19&end=2026-11-20')
        ->assertInertia(fn (Assert $page) => $page
            ->where('days.0.reconciliation.matches', false)
            ->where('days.0.reconciliation.difference', '-$0.000000001'));
});

it('reports a generation on the UTC day it completed, not the day it was created', function () {
    Generation::factory()->succeeded()->for($this->admin)->create([
        'created_at' => '2026-11-18 23:59:30',
        'completed_at' => '2026-11-19 00:00:10',
    ]);
    fakeUsage([['2026-11-18', 0, '0.000000000'], ['2026-11-19', 1, '0.056525000']]);

    $this->actingAs($this->admin)
        ->get('/admin/report?start=2026-11-18&end=2026-11-19')
        ->assertInertia(fn (Assert $page) => $page
            ->where('days.0.generations', 0)
            ->where('days.1.generations', 1)
            ->where('days.1.reconciliation.matches', true));
});

it('defaults to the last 30 days and rejects ranges over 92 days', function () {
    fakeUsage([]);

    $this->actingAs($this->admin)->get('/admin/report')
        ->assertInertia(fn (Assert $page) => $page
            ->where('filters.start', '2026-10-22')
            ->where('filters.end', '2026-11-20')
            ->has('days', 30));

    $this->actingAs($this->admin)->get('/admin/report?start=2026-01-01&end=2026-11-20')
        ->assertSessionHasErrors('start');
});

it('still renders when Pixelforge usage is unavailable', function () {
    Http::fake(['pixelforge.test/*' => Http::response('down', 503)]);

    $this->actingAs($this->admin)->get('/admin/report')
        ->assertInertia(fn (Assert $page) => $page
            ->where('pixelforgeAvailable', false)
            ->where('days.0.reconciliation', null));
});
