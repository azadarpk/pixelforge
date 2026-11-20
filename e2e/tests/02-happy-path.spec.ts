import { expect, test } from '@playwright/test';
import { card, evidence, generationByPrompt, ledgerRows, RUN, submitGeneration, toNano, watchUntilFinal } from './support';

test('2. happy path: Queued → Processing → Succeeded without reloading', async ({ page }) => {
    const prompt = `a lighthouse at dawn [succeed] ${RUN}`;
    const created = await submitGeneration(page, prompt);

    // Inertia's partial reloads update the URL with replaceState, which Playwright also
    // reports as a navigation; a full page load is what must not happen, so count loads
    // and check a marker on the window survives.
    let loads = 0;
    page.on('load', () => loads++);
    await page.evaluate(() => ((window as unknown as { e2eMarker: number }).e2eMarker = 1));

    const seen = await watchUntilFinal(page, prompt, 4 * 60_000);
    const row = await generationByPrompt(prompt);
    evidence('generation', { id: row.id, pixelforge_id: row.pixelforge_id, labels: seen.labels, charge_nano: row.charge_nano });

    expect(loads, 'History must update through its own polling, not a page load').toBe(0);
    expect(await page.evaluate(() => (window as unknown as { e2eMarker?: number }).e2eMarker)).toBe(1);
    expect(seen.labels).toEqual(['Queued', 'Processing', 'Succeeded']);
    await expect(card(page, prompt).locator('img')).toBeVisible();

    const price = card(page, prompt).locator('dt:text-is("Price") + dd');
    const exact = toNano((await price.getAttribute('title')) ?? '');
    expect(exact).toBe(BigInt(row.charge_nano!));
    expect(exact >= BigInt(created.estimated_charge_min_nano) && exact <= BigInt(created.estimated_charge_max_nano)).toBe(true);
    evidence('price vs estimate', { charge: exact.toString(), min: created.estimated_charge_min_nano, max: created.estimated_charge_max_nano });

    expect((await ledgerRows(row.id)).map((r) => r.type)).toEqual(['reservation', 'reservation_release', 'charge']);
});
