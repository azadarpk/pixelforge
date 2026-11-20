import { expect, test } from '@playwright/test';
import { evidence, login, seededAccount, waitForIdle } from './support';

test("13. admin report: today's row matches Pixelforge", async ({ browser }) => {
    await waitForIdle();
    const context = await browser.newContext({ storageState: { cookies: [], origins: [] } });
    const page = await context.newPage();
    await login(page, seededAccount('admin@example.com'));

    const today = new Date().toISOString().slice(0, 10); // UTC, like the report
    const row = page.locator('tbody tr').filter({ has: page.locator('td', { hasText: today }) }).first();

    await page.goto('/admin/report');
    // Pixelforge's usage is cached for 60 s by the app: if it's stale, look again once.
    if ((await row.locator('[title="Matches Pixelforge exactly"]').count()) === 0) {
        await page.waitForTimeout(65_000);
        await page.reload();
    }
    evidence("today's row", (await row.innerText()).replace(/\s+/g, ' '));
    await expect(row.locator('[title="Matches Pixelforge exactly"]')).toBeVisible();
    await context.close();
});
