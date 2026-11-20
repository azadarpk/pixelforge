import { expect, test } from '@playwright/test';
import { evidence, generationByPrompt, RUN, sql, submitGeneration, toNano, waitForIdle, watchUntilFinal } from './support';

test('12a. balance drops by exactly the actual charge', async ({ page }) => {
    await waitForIdle();
    const [user] = await sql<{ id: string; balance_nano: string }>(`select id, balance_nano from users where email = 'demo@example.com'`);
    const before = BigInt(user.balance_nano);

    const prompt = `[succeed] balance test ${RUN}`;
    await submitGeneration(page, prompt);
    await watchUntilFinal(page, prompt, 4 * 60_000);
    const row = await generationByPrompt(prompt);

    const after = BigInt((await sql(`select balance_nano from users where id = $1`, [user.id]))[0].balance_nano!);
    await page.reload();
    const badge = toNano(((await page.locator('a[title^="Balance"]').first().getAttribute('title')) ?? '').match(/\$[\d.]+/)![0]);
    evidence('balance', { generation: row.id, before: before.toString(), charge: row.charge_nano, after: after.toString(), badge: badge.toString() });

    expect(after).toBe(before - BigInt(row.charge_nano!));
    expect(badge).toBe(after);
});

test('12b. Generate is disabled when the balance cannot cover the maximum, and re-enabled after buying credits', async ({ browser }) => {
    // A fresh account starts at $0.00.
    const context = await browser.newContext({ storageState: { cookies: [], origins: [] } });
    const page = await context.newPage();
    const email = `${RUN}-${Date.now()}@example.test`;
    await page.goto('/register');
    await page.locator('#name').fill('E2E Balance');
    await page.locator('#email').fill(email);
    await page.locator('#password').fill(`Pw-${RUN}-x9!`);
    await page.locator('#password_confirmation').fill(`Pw-${RUN}-x9!`);
    await page.locator('form button[type="submit"]').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/register'));

    const fill = async () => {
        await page.goto('/generations/create');
        await page.locator('#prompt').fill('a castle in the clouds, very detailed');
        await page.getByRole('button', { name: /^high$/i }).click();
        await expect(page.getByText(/at most \$/i).first()).toBeVisible();
    };
    const generate = page.getByRole('button', { name: 'Generate', exact: true });

    await fill();
    await expect(generate).toBeDisabled();
    const message = page.getByRole('alert').filter({ hasText: 'more than your balance' });
    await expect(message).toBeVisible();
    await expect(message.getByRole('link', { name: 'Buy credits' })).toBeVisible();
    evidence('blocked message', (await message.innerText()).replace(/\s+/g, ' '));

    await page.goto('/credits');
    await page.getByRole('button', { name: /^Buy \$1\.0000$/ }).click();
    await expect(page.locator('p.text-3xl')).toHaveText('$1.0000');

    await fill();
    await expect(generate).toBeEnabled();
    await expect(page.getByRole('alert').filter({ hasText: 'more than your balance' })).toHaveCount(0);
    evidence('account', email);
    await context.close();
});
