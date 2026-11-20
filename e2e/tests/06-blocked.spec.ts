import { expect, test } from '@playwright/test';
import { card, evidence, generationByPrompt, ledgerRows, RUN, submitGeneration, watchUntilFinal } from './support';

test('6. [blocked] fails at once with a clear message, nothing created or charged', async ({ page }) => {
    const prompt = `[blocked] test ${RUN}`;
    const started = Date.now();
    await submitGeneration(page, prompt);

    const seen = await watchUntilFinal(page, prompt, 60_000);
    const seconds = Math.round((Date.now() - started) / 1000);
    const row = await generationByPrompt(prompt);
    const ledger = await ledgerRows(row.id);
    evidence('generation', { id: row.id, pixelforge_id: row.pixelforge_id, error_code: row.error_code, seconds, ledger });

    expect(seen.final.label).toBe('Failed');
    expect(seconds).toBeLessThan(20);
    await expect(card(page, prompt).getByRole('alert')).toHaveText('Your prompt was rejected by the content policy. You were not charged.');
    expect(row.pixelforge_id).toBeNull();
    expect(row.error_code).toBe('content_policy_violation');
    expect(row.charge_nano).toBe('0');
    expect(ledger.map((r) => r.type)).toEqual(['reservation', 'reservation_release']);
});
