import { createHmac } from 'node:crypto';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { expect, type Locator, type Page, test } from '@playwright/test';
import { Client } from 'pg';

/** Makes this run's prompts unique, so History rows and DB rows can be told apart. */
export const RUN = `e2e-${Date.now().toString(36)}`;

export function env(name: string): string {
    const value = process.env[name];
    if (!value) {
        throw new Error(`${name} is not set (make e2e passes the app's .env)`);
    }
    return value;
}

/** Seeded credentials, read from the seeder itself so the tests follow it. */
export function seededAccount(email: string): { email: string; password: string } {
    const seeder = readFileSync(path.resolve(__dirname, '../../database/seeders/DatabaseSeeder.php'), 'utf8');
    const escaped = email.replace(/[.]/g, '\\.');
    const match = seeder.match(new RegExp(`'${escaped}',\\s*'[^']*',\\s*env\\('(\\w+)'\\)\\s*\\?:\\s*'([^']*)'`));
    if (!match) {
        throw new Error(`No seeded account ${email} in DatabaseSeeder.php`);
    }
    return { email, password: process.env[match[1]] || match[2] };
}

export async function login(page: Page, account: { email: string; password: string }): Promise<void> {
    await page.goto('/login');
    await page.locator('#email').fill(account.email);
    await page.locator('#password').fill(account.password);
    await page.locator('form button[type="submit"]').click();
    await page.waitForURL((url) => !url.pathname.startsWith('/login'));
}

export async function sql<T = Record<string, string | null>>(text: string, params: unknown[] = []): Promise<T[]> {
    const client = new Client({
        host: env('DB_HOST'),
        port: Number(process.env.DB_PORT ?? 5432),
        database: env('DB_DATABASE'),
        user: env('DB_USERNAME'),
        password: env('DB_PASSWORD'),
    });
    await client.connect();
    try {
        return (await client.query(text, params)).rows as T[];
    } finally {
        await client.end();
    }
}

export type GenerationRow = {
    id: string;
    uuid: string;
    user_id: string;
    pixelforge_id: string | null;
    status: string;
    error_code: string | null;
    error_message: string | null;
    estimated_charge_min_nano: string;
    estimated_charge_max_nano: string;
    provider_cost_nano: string | null;
    charge_nano: string | null;
    submit_attempts: string;
};

export async function generationByPrompt(prompt: string): Promise<GenerationRow> {
    const [row] = await sql<GenerationRow>('select * from generations where prompt = $1 order by id desc limit 1', [prompt]);
    if (!row) {
        throw new Error(`No generation with prompt ${prompt}`);
    }
    return row;
}

export async function ledgerRows(generationId: string): Promise<{ type: string; amount_nano: string }[]> {
    return sql('select type, amount_nano from ledger_entries where generation_id = $1 order by id', [generationId]);
}

/** Records evidence that ends up in the JSON report and the console. */
export function evidence(label: string, value: unknown): void {
    const text = typeof value === 'string' ? value : JSON.stringify(value);
    test.info().annotations.push({ type: label, description: text });
    console.log(`  [${test.info().title}] ${label}: ${text}`);
}

type Options = { size?: string; quality?: string; references?: string[] };

export async function fillForm(page: Page, prompt: string, options: Options = {}): Promise<void> {
    await page.locator('#prompt').fill(prompt);
    await page.getByRole('button', { name: options.size ?? '1024x1024', exact: true }).click();
    await page.getByRole('button', { name: new RegExp(`^${options.quality ?? 'medium'}$`, 'i') }).click();

    const references = options.references ?? [];
    const existing = page.getByRole('button', { name: /^Remove reference image/ });
    while ((await existing.count()) > 0) {
        await existing.first().click();
    }
    for (const [i, url] of references.entries()) {
        await page.getByRole('button', { name: 'Add reference image' }).click();
        await page.getByLabel(`Reference image ${i + 1}`, { exact: true }).fill(url);
    }
}

/** Fills the Generate form, waits for the price, submits, and returns the new DB row. */
export async function submitGeneration(page: Page, prompt: string, options: Options = {}): Promise<GenerationRow> {
    await page.goto('/generations/create');
    await fillForm(page, prompt, options);
    await expect(page.getByText(/at most \$/i).first()).toBeVisible();
    await page.getByRole('button', { name: 'Generate', exact: true }).click();
    await page.waitForURL(/\/generations$/);
    return generationByPrompt(prompt);
}

export function card(page: Page, prompt: string): Locator {
    return page.locator('article').filter({ hasText: prompt });
}

export async function cardStatus(page: Page, prompt: string): Promise<{ label: string; hint: string; text: string }> {
    const c = card(page, prompt);
    const label = ((await c.locator('[data-slot="badge"]').first().textContent()) ?? '').trim();
    const text = (await c.innerText()).replace(/\s+/g, ' ');
    const hint = ((await c.locator('[data-slot="badge"] + span').first().textContent({ timeout: 500 }).catch(() => '')) ?? '').trim();
    return { label, hint, text };
}

/**
 * Watches one History card WITHOUT reloading the page (the page's own polling must
 * update it) and returns every distinct status label/hint seen, until a final status.
 */
export async function watchUntilFinal(
    page: Page,
    prompt: string,
    timeoutMs: number,
): Promise<{ labels: string[]; hints: string[]; final: { label: string; hint: string; text: string }; processingMs: number }> {
    const labels: string[] = [];
    const hints: string[] = [];
    const started = Date.now();
    let processingSince: number | null = null;
    let processingMs = 0;

    while (Date.now() - started < timeoutMs) {
        const status = await cardStatus(page, prompt);
        if (labels[labels.length - 1] !== status.label) {
            labels.push(status.label);
        }
        if (status.hint && !hints.includes(status.hint)) {
            hints.push(status.hint);
        }
        if (status.label === 'Processing') {
            processingSince ??= Date.now();
            processingMs = Date.now() - processingSince;
        }
        if (status.label === 'Succeeded' || status.label === 'Failed') {
            return { labels, hints, final: status, processingMs };
        }
        await page.waitForTimeout(500);
    }
    throw new Error(`"${prompt}" did not finish within ${timeoutMs / 1000}s; seen ${labels.join(' → ')}`);
}

/** "$0.0577" or "$0.057700000" → nanodollars, as a BigInt (no floats). */
export function toNano(display: string): bigint {
    const match = display.trim().match(/^(-)?\$(\d+)\.(\d+)$/);
    if (!match) {
        throw new Error(`Not a dollar amount: ${display}`);
    }
    const [, sign, whole, fraction] = match;
    const nano = BigInt(whole) * 1_000_000_000n + BigInt(fraction.padEnd(9, '0').slice(0, 9));
    return sign ? -nano : nano;
}

export function signature(body: string, timestamp: number): string {
    const hmac = createHmac('sha256', env('PIXELFORGE_WEBHOOK_SECRET')).update(`${timestamp}.${body}`).digest('hex');
    return `t=${timestamp},v1=${hmac}`;
}

export async function pixelforge(pathAndQuery: string): Promise<Record<string, unknown>> {
    const response = await fetch(`${env('PIXELFORGE_BASE_URL').replace(/\/$/, '')}/${pathAndQuery}`, {
        headers: { Authorization: `Bearer ${env('PIXELFORGE_API_KEY')}`, Accept: 'application/json' },
    });
    if (!response.ok) {
        throw new Error(`Pixelforge ${pathAndQuery} → ${response.status}: ${await response.text()}`);
    }
    return (await response.json()) as Record<string, unknown>;
}

/** Waits until none of the demo user's generations is still in flight. */
export async function waitForIdle(timeoutMs = 5 * 60_000): Promise<void> {
    await expect
        .poll(
            async () =>
                (await sql(`select count(*) as n from generations where status not in ('succeeded', 'failed')`))[0].n,
            { timeout: timeoutMs, intervals: [2000] },
        )
        .toBe('0');
}
