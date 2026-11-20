<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\CreateGeneration;
use App\Http\Presenters\GenerationPresenter;
use App\Http\Requests\GenerationRequest;
use App\Services\Billing\InsufficientBalanceException;
use App\Services\Pricing\CostCalculator;
use App\Services\Pricing\PricingCatalog;
use App\Services\Pricing\PricingUnavailableException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class GenerationController extends Controller
{
    public function index(Request $request): Response
    {
        $generations = $request->user()
            ->generations()
            ->latest('id')
            ->paginate(10)
            ->through(fn ($g) => GenerationPresenter::generation($g));

        return Inertia::render('Generations/Index', [
            'generations' => $generations,
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Generations/Create', [
            'sizes' => GenerationRequest::SIZES,
            'qualities' => GenerationRequest::QUALITIES,
            'maxPromptChars' => GenerationRequest::MAX_PROMPT_CHARS,
            'maxReferenceImages' => GenerationRequest::MAX_REFERENCE_IMAGES,
        ]);
    }

    /** JSON price range for the form. The server is the single source of the formula. */
    public function estimate(GenerationRequest $request, PricingCatalog $pricing, CostCalculator $calculator): JsonResponse
    {
        try {
            $current = $pricing->current();
        } catch (PricingUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        $estimate = $calculator->estimate(
            $request->validated('prompt'),
            $request->validated('size'),
            $request->validated('quality'),
            count($request->validated('reference_images')),
            $current,
        );

        $balance = $request->user()->balance_nano;

        return response()->json([
            ...GenerationPresenter::estimate($estimate),
            // Compared on the server so the front end never handles money values.
            'can_afford' => $balance >= $estimate->chargeMaxNano,
        ]);
    }

    public function store(GenerationRequest $request, CreateGeneration $create): RedirectResponse
    {
        try {
            $create->handle($request->user(), $request->validated());
        } catch (PricingUnavailableException $e) {
            Inertia::flash('toast', ['type' => 'error', 'message' => $e->getMessage()]);

            return back();
        } catch (InsufficientBalanceException $e) {
            return back()->withErrors(['balance' => $e->getMessage()]);
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Generation submitted. You are only charged if it succeeds.']);

        return to_route('generations.index');
    }
}
