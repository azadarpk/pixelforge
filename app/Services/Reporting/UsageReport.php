<?php

declare(strict_types=1);

namespace App\Services\Reporting;

use App\Enums\GenerationStatus;
use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use App\Services\Pixelforge\PixelforgeException;
use App\Support\Nanodollars;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Spend, provider cost and profit for succeeded generations, grouped by the UTC date
 * of completed_at — the day Pixelforge bills a generation on — so our numbers can be
 * compared one-to-one with GET /v1/usage.
 */
final class UsageReport
{
    public function __construct(private readonly PixelforgeClient $client) {}

    /**
     * @return list<array{date: string, generations: int, spend_nano: int, cost_nano: int}>
     */
    public function perDay(CarbonImmutable $start, CarbonImmutable $end): array
    {
        $rows = $this->succeededBetween($start, $end)
            ->selectRaw('DATE(generations.completed_at) as day, COUNT(*) as generations, SUM(generations.charge_nano) as spend, SUM(generations.provider_cost_nano) as cost')
            ->groupByRaw('DATE(generations.completed_at)')
            ->get()
            ->keyBy('day');

        // One row per day, including days without generations (like /v1/usage).
        $days = [];
        for ($day = $start; $day->lte($end); $day = $day->addDay()) {
            $row = $rows->get($day->toDateString());
            $days[] = [
                'date' => $day->toDateString(),
                'generations' => (int) ($row->generations ?? 0),
                // SUM() of a bigint comes back as an int or a numeric string depending
                // on the driver; (int) on a digit string is exact.
                'spend_nano' => (int) ($row->spend ?? 0),
                'cost_nano' => (int) ($row->cost ?? 0),
            ];
        }

        return $days;
    }

    /**
     * @return list<array{date: string, user: string, generations: int, spend_nano: int, cost_nano: int}>
     */
    public function perUserPerDay(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return $this->succeededBetween($start, $end)
            ->join('users', 'users.id', '=', 'generations.user_id')
            ->selectRaw('DATE(generations.completed_at) as day, users.email as user, COUNT(*) as generations, SUM(generations.charge_nano) as spend, SUM(generations.provider_cost_nano) as cost')
            ->groupByRaw('DATE(generations.completed_at), users.email')
            ->orderBy('day')
            ->orderBy('user')
            ->get()
            ->map(fn ($row) => [
                'date' => (string) $row->day,
                'user' => (string) $row->user,
                'generations' => (int) $row->generations,
                'spend_nano' => (int) $row->spend,
                'cost_nano' => (int) $row->cost,
            ])
            ->all();
    }

    /**
     * @return list<array{user: string, generations: int, spend_nano: int, cost_nano: int}>
     */
    public function perUser(CarbonImmutable $start, CarbonImmutable $end): array
    {
        return $this->succeededBetween($start, $end)
            ->join('users', 'users.id', '=', 'generations.user_id')
            ->selectRaw('users.email as user, COUNT(*) as generations, SUM(generations.charge_nano) as spend, SUM(generations.provider_cost_nano) as cost')
            ->groupBy('users.email')
            ->orderBy('user')
            ->get()
            ->map(fn ($row) => [
                'user' => (string) $row->user,
                'generations' => (int) $row->generations,
                'spend_nano' => (int) $row->spend,
                'cost_nano' => (int) $row->cost,
            ])
            ->all();
    }

    /**
     * Pixelforge's own numbers for the API key we use, keyed by date, or null when
     * Pixelforge can't be reached (the report still renders without the check).
     *
     * @return array<string, array{generations: int, cost_nano: int}>|null
     */
    public function pixelforgeUsage(CarbonImmutable $start, CarbonImmutable $end): ?array
    {
        $key = 'pixelforge.usage.'.$start->toDateString().'.'.$end->toDateString();

        try {
            // Cached briefly: the report is reloaded often and the 60 req/min limit is shared.
            $data = Cache::remember($key, 60, fn () => $this->client->usage($start->toDateString(), $end->toDateString()));
        } catch (PixelforgeException $e) {
            Log::warning('Could not fetch Pixelforge usage for the admin report.', ['code' => $e->errorCode]);

            return null;
        }

        $byDate = [];
        foreach ($data['data'] ?? [] as $day) {
            $byDate[$day['date']] = [
                'generations' => (int) $day['generations'],
                'cost_nano' => Nanodollars::fromUsd((string) $day['cost_usd']),
            ];
        }

        return $byDate;
    }

    /** @return Builder<Generation> */
    private function succeededBetween(CarbonImmutable $start, CarbonImmutable $end): Builder
    {
        return Generation::query()
            ->where('generations.status', GenerationStatus::Succeeded)
            ->where('generations.completed_at', '>=', $start->startOfDay())
            ->where('generations.completed_at', '<', $end->addDay()->startOfDay());
    }
}
