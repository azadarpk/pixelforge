import { expect, test } from '@playwright/test';
import { evidence, generationByPrompt, RUN, sql, submitGeneration, watchUntilFinal } from './support';

// Run with the ngrok tunnel stopped: make e2e-no-webhook
test('11. polling fallback finishes a generation without webhooks @no-webhook', async ({ page }) => {
    const prompt = `[succeed] no webhook test ${RUN}`;
    const started = Date.now();
    await submitGeneration(page, prompt);

    const seen = await watchUntilFinal(page, prompt, 6 * 60_000);
    const row = await generationByPrompt(prompt);
    const webhooks = await sql('select count(*) as n from webhook_events where pixelforge_generation_id = $1', [row.pixelforge_id]);
    const seconds = Math.round((Date.now() - started) / 1000);
    evidence('generation', { id: row.id, pixelforge_id: row.pixelforge_id, labels: seen.labels, seconds, webhooksReceived: webhooks[0].n, charge_nano: row.charge_nano });

    expect(seen.final.label).toBe('Succeeded');
    expect(webhooks[0].n, 'no webhook may have reached us, or this proves nothing').toBe('0');
    expect(seconds).toBeLessThan(5 * 60);
});
