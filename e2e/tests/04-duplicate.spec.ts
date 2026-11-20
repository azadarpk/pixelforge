import { expect, test } from '@playwright/test';
import { evidence, generationByPrompt, ledgerRows, RUN, sql, submitGeneration, watchUntilFinal } from './support';

test('4. [duplicate] webhooks charge exactly once', async ({ page }) => {
    const prompt = `[duplicate] test [succeed] ${RUN}`;
    await submitGeneration(page, prompt);

    const seen = await watchUntilFinal(page, prompt, 4 * 60_000);
    // Give the duplicate deliveries a moment to arrive after the first succeeded event.
    await page.waitForTimeout(10_000);
    const row = await generationByPrompt(prompt);
    const ledger = await ledgerRows(row.id);
    const events = await sql('select event_id, type, delivery_attempt from webhook_events where pixelforge_generation_id = $1 order by id', [row.pixelforge_id]);
    evidence('generation', { id: row.id, pixelforge_id: row.pixelforge_id, charge_nano: row.charge_nano, events, ledger });

    expect(seen.final.label).toBe('Succeeded');
    expect(ledger.filter((r) => r.type === 'charge')).toHaveLength(1);
    expect(ledger).toHaveLength(3);
});
