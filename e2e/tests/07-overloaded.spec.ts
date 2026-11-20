import { expect, test } from '@playwright/test';
import { card, evidence, generationByPrompt, ledgerRows, RUN, submitGeneration, watchUntilFinal } from './support';

test('7. [overloaded] retries visibly, then fails without charging', async ({ page }) => {
    const prompt = `[overloaded] test ${RUN}`;
    await submitGeneration(page, prompt);

    const seen = await watchUntilFinal(page, prompt, 6 * 60_000);
    const row = await generationByPrompt(prompt);
    const ledger = await ledgerRows(row.id);
    evidence('generation', { id: row.id, attempts: row.submit_attempts, hints: seen.hints, error: row.error_message, ledger });

    expect(seen.hints).toContain('Pixelforge is busy — retrying automatically');
    expect(seen.final.label).toBe('Failed');
    await expect(card(page, prompt).getByRole('alert')).toContainText('You were not charged.');
    expect(row.pixelforge_id).toBeNull();
    expect(row.charge_nano).toBe('0');
    expect(ledger.map((r) => r.type)).toEqual(['reservation', 'reservation_release']);
});
