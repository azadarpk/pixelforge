<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\ReportRequest;
use App\Services\Reporting\UsageReport;
use App\Support\Nanodollars;
use Inertia\Inertia;
use Inertia\Response;

final class ReportController extends Controller
{
    public function __invoke(ReportRequest $request, UsageReport $report): Response
    {
        $start = $request->start();
        $end = $request->end();

        $days = $report->perDay($start, $end);
        $pixelforge = $report->pixelforgeUsage($start, $end);

        $totals = ['generations' => 0, 'spend_nano' => 0, 'cost_nano' => 0];
        foreach ($days as $day) {
            $totals['generations'] += $day['generations'];
            $totals['spend_nano'] += $day['spend_nano'];
            $totals['cost_nano'] += $day['cost_nano'];
        }

        return Inertia::render('Admin/Report', [
            'filters' => ['start' => $start->toDateString(), 'end' => $end->toDateString()],
            'pixelforgeAvailable' => $pixelforge !== null,
            'days' => array_map(fn (array $day) => [
                ...self::money($day),
                'date' => $day['date'],
                'reconciliation' => $pixelforge === null ? null : self::reconcile($day, $pixelforge[$day['date']] ?? null),
            ], $days),
            'perUserPerDay' => array_map(fn (array $row) => [...self::money($row), 'date' => $row['date'], 'user' => $row['user']], $report->perUserPerDay($start, $end)),
            'perUser' => array_map(fn (array $row) => [...self::money($row), 'user' => $row['user']], $report->perUser($start, $end)),
            'totals' => self::money($totals),
        ]);
    }

    /**
     * @param  array{generations: int, spend_nano: int, cost_nano: int}  $row
     * @return array<string, int|string>
     */
    private static function money(array $row): array
    {
        return [
            'generations' => $row['generations'],
            'spend' => Nanodollars::formatExact($row['spend_nano']),
            'cost' => Nanodollars::formatExact($row['cost_nano']),
            'profit' => Nanodollars::formatExact($row['spend_nano'] - $row['cost_nano']),
        ];
    }

    /**
     * Our provider cost must equal Pixelforge's to the nanodollar, and the counts must match.
     *
     * @param  array{generations: int, cost_nano: int}  $ours
     * @param  array{generations: int, cost_nano: int}|null  $theirs
     * @return array<string, bool|int|string>
     */
    private static function reconcile(array $ours, ?array $theirs): array
    {
        $theirs ??= ['generations' => 0, 'cost_nano' => 0];

        return [
            'matches' => $ours['cost_nano'] === $theirs['cost_nano'] && $ours['generations'] === $theirs['generations'],
            'generations' => $theirs['generations'],
            'cost' => Nanodollars::formatExact($theirs['cost_nano']),
            'difference' => Nanodollars::formatExact($ours['cost_nano'] - $theirs['cost_nano']),
            'generations_difference' => $ours['generations'] - $theirs['generations'],
        ];
    }
}
