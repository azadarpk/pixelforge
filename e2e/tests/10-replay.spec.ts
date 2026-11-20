import { expect, test } from '@playwright/test';
import { evidence, ledgerRows, signature, sql } from './support';

test('10. replayed and out-of-order webhooks change nothing', async ({ request }) => {
    const [succeeded] = await sql<{ payload: string; generation_id: string; pixelforge_id: string }>(
        `select e.payload::text as payload, g.id as generation_id, g.pixelforge_id from webhook_events e
         join generations g on g.pixelforge_id = e.pixelforge_generation_id
         where e.type = 'generation.succeeded' and g.status = 'succeeded' order by e.id desc limit 1`,
    );
    expect(succeeded, 'a stored succeeded webhook from an earlier scenario').toBeTruthy();
    const [processing] = await sql<{ payload: string }>(
        `select payload::text as payload from webhook_events where type = 'generation.processing' and pixelforge_generation_id = $1 limit 1`,
        [succeeded.pixelforge_id],
    );

    const before = { ledger: await ledgerRows(succeeded.generation_id), generation: (await sql('select status, charge_nano from generations where id = $1', [succeeded.generation_id]))[0] };
    const events = await sql('select count(*) as n from webhook_events');

    const send = async (body: string) => {
        const response = await request.post('/webhooks/pixelforge', {
            data: body,
            headers: { 'Content-Type': 'application/json', 'Pixelforge-Signature': signature(body, Math.floor(Date.now() / 1000)) },
        });
        return response.status();
    };

    const statuses = {
        succeededAgain1: await send(succeeded.payload),
        succeededAgain2: await send(succeeded.payload),
        oldProcessing: processing ? await send(processing.payload) : null,
        // Same old state under a new event id, so the state machine (not the dedupe) must ignore it.
        oldProcessingNewId: processing
            ? await send(JSON.stringify({ ...JSON.parse(processing.payload), id: `evt_e2e_${Date.now()}` }))
            : null,
    };

    const after = { ledger: await ledgerRows(succeeded.generation_id), generation: (await sql('select status, charge_nano from generations where id = $1', [succeeded.generation_id]))[0] };
    const eventsAfter = await sql('select count(*) as n from webhook_events');
    evidence('replay', { generation: succeeded.generation_id, pixelforge_id: succeeded.pixelforge_id, statuses, before, after, events: [events[0].n, eventsAfter[0].n] });

    expect(statuses.succeededAgain1).toBe(200);
    expect(statuses.succeededAgain2).toBe(200);
    expect(processing, 'a stored processing webhook for the same generation').toBeTruthy();
    expect(statuses.oldProcessing).toBe(200);
    expect([200, 204]).toContain(statuses.oldProcessingNewId);
    expect(after).toEqual(before);
});
