import { expect, test } from '@playwright/test';
import { evidence, signature } from './support';

const ping = JSON.stringify({ id: 'evt_e2e_security', object: 'event', type: 'ping', created_at: new Date().toISOString(), data: {} });

test('9. webhooks with a fake signature or an old timestamp are rejected', async ({ request }) => {
    const now = Math.floor(Date.now() / 1000);
    const post = (header: string) =>
        request.post('/webhooks/pixelforge', { data: ping, headers: { 'Content-Type': 'application/json', 'Pixelforge-Signature': header } });

    const fake = await post(`t=${now},v1=${'0'.repeat(64)}`);
    const stale = await post(signature(ping, now - 600));
    const valid = await post(signature(ping, now));
    evidence('statuses', { fake: fake.status(), stale: stale.status(), valid: valid.status() });

    expect(fake.status()).toBe(400);
    expect(stale.status()).toBe(400);
    // Control: the same body correctly signed now is accepted, so the 400s were about the signature.
    expect(valid.status()).toBe(204);
});
