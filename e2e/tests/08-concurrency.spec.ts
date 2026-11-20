import { expect, test } from '@playwright/test';
import { evidence, pixelforge, RUN, sql, submitGeneration } from './support';

test('8. five at once: at most 3 active at Pixelforge, the rest wait, all succeed', async ({ page }) => {
    const prompts = [1, 2, 3, 4, 5].map((n) => `concurrency ${n} [succeed] ${RUN}`);
    const ids: string[] = [];
    for (const prompt of prompts) {
        ids.push((await submitGeneration(page, prompt)).id);
    }

    let maxActiveLocal = 0;
    let maxActiveAtPixelforge = 0;
    let waitingWhileFull = 0;
    let lastPixelforgeCheck = 0;
    const hintsSeen = new Set<string>();
    const deadline = Date.now() + 6 * 60_000;

    for (;;) {
        const rows = await sql<{ status: string }>('select status from generations where id = any($1::bigint[])', [ids]);
        const active = rows.filter((r) => r.status === 'queued' || r.status === 'processing').length;
        const submitting = rows.filter((r) => r.status === 'submitting').length;
        maxActiveLocal = Math.max(maxActiveLocal, active);
        if (active === 3 && submitting > 0) {
            waitingWhileFull++;
        }
        for (const hint of await page.locator('[data-slot="badge"] + span').allTextContents()) {
            hintsSeen.add(hint.trim());
        }

        // Pixelforge's own view, sparingly: the 60 requests/minute limit is per account.
        if (Date.now() - lastPixelforgeCheck > 5000) {
            lastPixelforgeCheck = Date.now();
            const list = (await pixelforge('generations?limit=20')) as { data: { status: string }[] };
            const activeThere = list.data.filter((g) => g.status === 'queued' || g.status === 'processing').length;
            maxActiveAtPixelforge = Math.max(maxActiveAtPixelforge, activeThere);
        }

        if (rows.every((r) => r.status === 'succeeded' || r.status === 'failed')) {
            break;
        }
        if (Date.now() > deadline) {
            throw new Error(`Not all finished: ${rows.map((r) => r.status).join(', ')}`);
        }
        await page.waitForTimeout(1000);
    }

    const final = await sql<{ id: string; status: string; charge_nano: string }>('select id, status, charge_nano from generations where id = any($1::bigint[]) order by id', [ids]);
    evidence('result', { final, maxActiveLocal, maxActiveAtPixelforge, waitingWhileFull, hintsSeen: [...hintsSeen] });

    expect(final.map((r) => r.status)).toEqual(['succeeded', 'succeeded', 'succeeded', 'succeeded', 'succeeded']);
    expect(maxActiveAtPixelforge).toBeLessThanOrEqual(3);
    expect(maxActiveLocal).toBeLessThanOrEqual(3);
    expect(hintsSeen).toContain('Waiting for a free slot at Pixelforge');
});
