<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Current Pixelforge rates for estimates. Never used for actual costs: those use the
 * rates stored on each generation.
 */
final class PricingCatalog
{
    public const CACHE_KEY = 'pixelforge.pricing';

    public const LAST_GOOD_KEY = 'pixelforge.pricing.last_good';

    public const TTL_SECONDS = 600;

    public function __construct(private readonly PixelforgeClient $client) {}

    /** @throws PricingUnavailableException */
    public function current(): Pricing
    {
        $cached = Cache::get(self::CACHE_KEY);
        if (is_array($cached)) {
            return Pricing::fromArray($cached);
        }

        try {
            $pricing = Pricing::fromArray($this->client->pricing());
        } catch (Throwable $e) {
            // Estimates must keep working if Pixelforge has a blip: fall back to the last
            // pricing we successfully fetched. With nothing to fall back to, give up.
            $lastGood = Cache::get(self::LAST_GOOD_KEY);
            if (! is_array($lastGood)) {
                throw new PricingUnavailableException($e);
            }

            Log::warning('Pixelforge pricing unavailable, using last known good pricing.', ['error' => $e->getMessage()]);

            return Pricing::fromArray($lastGood);
        }

        Cache::put(self::CACHE_KEY, $pricing->toArray(), self::TTL_SECONDS);
        Cache::forever(self::LAST_GOOD_KEY, $pricing->toArray());

        return $pricing;
    }
}
