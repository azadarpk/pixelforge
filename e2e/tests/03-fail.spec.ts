import { expect, test } from '@playwright/test';
import { card, evidence, generationByPrompt, ledgerRows, RUN, submitGeneration, watchUntilFinal } from './support';

test('3. [fail] ends Failed, with a friendly message and no charge', async ({ page }) => {
    const prompt = `[fail] test ${RUN}`;
    await submitGeneration(page, prompt);

    const seen = await watchUntilFinal(page, prompt, 4 * 60_000);
    const row = await generationByPrompt(prompt);
    const ledger = await ledgerRows(row.id);
    evidence('generation', { id: row.id, pixelforge_id: row.pixelforge_id, labels: seen.labels, error: row.error_message, ledger });

    expect(seen.final.label).toBe('Failed');
    await expect(card(page, prompt).getByRole('alert')).toHaveText("Pixelforge couldn't generate this image. You were not charged.");
    await expect(card(page, prompt).locator('dt:text-is("Price") + dd')).toHaveText('$0.00 — not charged');
    expect(row.charge_nano).toBe('0');
    expect(ledger.map((r) => r.type)).toEqual(['reservation', 'reservation_release']);
    expect(BigInt(ledger[0].amount_nano) + BigInt(ledger[1].amount_nano)).toBe(0n);
});
