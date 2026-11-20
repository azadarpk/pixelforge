<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\LedgerEntry;
use App\Services\Billing\Ledger;
use App\Support\Nanodollars;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Fake credit purchases: no payment provider, just a purchase ledger entry.
 */
final class CreditController extends Controller
{
    /** Pack id => price in USD. */
    public const PACKS = ['1' => '1.00', '5' => '5.00', '10' => '10.00'];

    public function index(Request $request): Response
    {
        $entries = $request->user()
            ->ledgerEntries()
            ->with('generation:id,prompt')
            ->latest('id')
            ->paginate(20)
            ->through(fn (LedgerEntry $entry) => [
                'id' => $entry->id,
                'label' => $entry->type->label(),
                'prompt' => $entry->generation?->prompt,
                'amount' => Nanodollars::formatExact($entry->amount_nano),
                'is_credit' => $entry->amount_nano > 0,
                'created_at' => $entry->created_at->toIso8601String(),
            ]);

        return Inertia::render('Credits/Index', [
            'packs' => collect(self::PACKS)->map(fn (string $usd, string $id) => [
                'id' => $id,
                'label' => Nanodollars::format(Nanodollars::fromUsd($usd)),
            ])->values(),
            'entries' => $entries,
        ]);
    }

    public function store(Request $request, Ledger $ledger): RedirectResponse
    {
        $validated = $request->validate(['pack' => ['required', Rule::in(array_keys(self::PACKS))]]);
        $nano = Nanodollars::fromUsd(self::PACKS[$validated['pack']]);

        $ledger->purchase($request->user(), $nano);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Added '.Nanodollars::format($nano).' in credits.']);

        return back();
    }
}
