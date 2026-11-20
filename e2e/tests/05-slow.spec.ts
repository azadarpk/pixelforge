import { expect, test } from '@playwright/test';
import { evidence, generationByPrompt, RUN, submitGeneration, watchUntilFinal } from './support';

test('5. [slow] stays Processing for a while, then succeeds', async ({ page }) => {
    const prompt = `[slow] test [succeed] ${RUN}`;
    await submitGeneration(page, prompt);

    const seen = await watchUntilFinal(page, prompt, 5 * 60_000);
    const row = await generationByPrompt(prompt);
    evidence('generation', { id: row.id, pixelforge_id: row.pixelforge_id, labels: seen.labels, processingSeconds: Math.round(seen.processingMs / 1000) });

    expect(seen.labels).toEqual(['Queued', 'Processing', 'Succeeded']);
    expect(seen.processingMs).toBeGreaterThan(45_000);
});
