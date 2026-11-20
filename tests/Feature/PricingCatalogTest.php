<?php

use App\Services\Pricing\PricingCatalog;
use App\Services\Pricing\PricingUnavailableException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['services.pixelforge.base_url' => 'https://pixelforge.test/v1']);
});

it('fetches pricing once and caches it', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::response(pixelforgePricing())]);

    $catalog = app(PricingCatalog::class);
    $catalog->current();
    $pricing = $catalog->current();

    Http::assertSentCount(1);
    expect($pricing->rates['reasoning_tokens'])->toBe('12.50')
        ->and($pricing->textTokenVariance)->toBe('0.15')
        ->and(Cache::get(PricingCatalog::LAST_GOOD_KEY))->not->toBeNull();
});

it('throws when Pixelforge is down and nothing was ever cached', function () {
    Http::fake(['pixelforge.test/v1/pricing' => Http::response('down', 503)]);

    app(PricingCatalog::class)->current();
})->throws(PricingUnavailableException::class);
