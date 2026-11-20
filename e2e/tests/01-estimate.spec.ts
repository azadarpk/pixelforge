import { expect, test } from '@playwright/test';
import { evidence, fillForm, toNano } from './support';

const exactRange = (page: import('@playwright/test').Page) => page.locator('p.text-2xl[title]');
const atMost = (page: import('@playwright/test').Page) => page.getByText(/at most \$/i).first();

test('1. estimate before submit updates live and matches the worked example', async ({ page }) => {
    await page.goto('/generations/create');
    await expect(page.getByText('Write a prompt to see the price.')).toBeVisible();

    await fillForm(page, 'a cat on a windowsill');
    await expect(atMost(page)).toBeVisible();
    const seen = [await exactRange(page).getAttribute('title')];

    // Each change must produce a different server-side estimate, without submitting.
    const changes: [string, () => Promise<void>][] = [
        ['quality high', () => page.getByRole('button', { name: /^high$/i }).click()],
        ['size 1536x1024', () => page.getByRole('button', { name: '1536x1024', exact: true }).click()],
        ['one reference URL', async () => {
            await page.getByRole('button', { name: 'Add reference image' }).click();
            await page.getByLabel('Reference image 1', { exact: true }).fill('https://example.com/ref-1.png');
        }],
    ];
    for (const [label, change] of changes) {
        await change();
        await expect.poll(() => exactRange(page).getAttribute('title'), { message: `estimate after ${label}` }).not.toBe(seen[seen.length - 1]);
        seen.push(await exactRange(page).getAttribute('title'));
    }
    evidence('estimates seen', seen);
    await expect(page.getByRole('row', { name: /Input images/ })).toContainText('765');

    // The docs' worked example: high, 1536x1024, exactly 400 characters, 2 references.
    const prompt = 'Worked example prompt '.padEnd(400, 'x');
    expect([...prompt].length).toBe(400);
    await fillForm(page, prompt, {
        quality: 'high',
        size: '1536x1024',
        references: ['https://example.com/ref-1.png', 'https://example.com/ref-2.png'],
    });
    await expect(exactRange(page)).toHaveAttribute('title', /– \$0\.467343750$/);
    await expect(page.getByRole('row', { name: /Input text/ })).toContainText('85 – 115');

    const shownMax = ((await page.locator('strong', { hasText: /at most/i }).textContent()) ?? '').replace(/^at most\s*/i, '');
    const exact = (await exactRange(page).getAttribute('title')) ?? '';
    evidence('worked example', { exact, shownMax });
    // The rounded "at most" may never be below the real maximum, and within $0.0001 of it.
    expect(toNano(shownMax) >= 467_343_750n).toBe(true);
    expect(toNano(shownMax) - 467_343_750n < 100_000n).toBe(true);
});
