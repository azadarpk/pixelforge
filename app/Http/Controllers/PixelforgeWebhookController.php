<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\ApplyGenerationSnapshot;
use App\Models\Generation;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\WebhookSignature;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pixelforge delivers events at least once, in any order, sometimes before our create
 * request has returned. Everything here is DB-only so we answer well within 10 seconds.
 */
final class PixelforgeWebhookController extends Controller
{
    public function __invoke(Request $request, WebhookSignature $signature, ApplyGenerationSnapshot $apply): Response
    {
        // Verify against the exact bytes we received, before trusting anything in them.
        $rawBody = $request->getContent();
        if (! $signature->verify($rawBody, $request->header('Pixelforge-Signature'), time())) {
            return response('Invalid signature.', 400);
        }

        $event = json_decode($rawBody, true);
        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! is_string($event['type'] ?? null)) {
            return response('Malformed event.', 400);
        }

        if ($event['type'] === 'ping') {
            return response()->noContent();
        }

        $object = $event['data']['object'] ?? null;
        if (! is_array($object) || ! is_string($object['id'] ?? null)) {
            return response('Malformed event.', 400);
        }

        try {
            // Recording the event and applying it share one transaction: if applying
            // fails, the event row rolls back too, we return 500 and Pixelforge retries.
            return DB::transaction(fn () => $this->process($request, $event, $object, $apply));
        } catch (Throwable $e) {
            report($e);

            return response('Processing failed.', 500);
        }
    }

    /**
     * @param  array<string, mixed>  $event
     * @param  array<string, mixed>  $object
     */
    private function process(Request $request, array $event, array $object, ApplyGenerationSnapshot $apply): Response
    {
        // ON CONFLICT DO NOTHING: a duplicate delivery inserts 0 rows without aborting
        // the transaction (which a caught unique-violation would on PostgreSQL).
        $inserted = WebhookEvent::query()->insertOrIgnore([
            'event_id' => $event['id'],
            'type' => $event['type'],
            'pixelforge_generation_id' => $object['id'],
            'delivery_attempt' => (int) $request->header('Pixelforge-Delivery-Attempt', '1'),
            'payload' => json_encode($event),
            'received_at' => now(),
        ]);

        if ($inserted === 0) {
            return response('Duplicate event ignored.', 200);
        }

        $generation = $this->findGeneration($object);
        if ($generation === null) {
            Log::warning('Pixelforge webhook for an unknown generation.', ['event' => $event['id'], 'generation' => $object['id']]);

            return response('Unknown generation.', 200);
        }

        $apply->handle($generation, $object);

        return response()->noContent();
    }

    /**
     * The webhook can beat the create response, when we don't know the Pixelforge id
     * yet — so also match on our own uuid, echoed back as metadata.local_id.
     *
     * @param  array<string, mixed>  $object
     */
    private function findGeneration(array $object): ?Generation
    {
        $generation = Generation::query()->where('pixelforge_id', $object['id'])->first();

        $localId = $object['metadata']['local_id'] ?? null;
        if ($generation === null && is_string($localId)) {
            $generation = Generation::query()->where('uuid', $localId)->first();
        }

        return $generation;
    }
}
