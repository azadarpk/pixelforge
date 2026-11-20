import { defineConfig } from '@playwright/test';

/**
 * Runs against the real stack and the real Pixelforge API, one test at a time in file
 * order (the account allows 3 concurrent generations). See e2e/README.md.
 */
export default defineConfig({
    testDir: './tests',
    fullyParallel: false,
    workers: 1,
    retries: 0,
    timeout: 6 * 60_000,
    expect: { timeout: 15_000 },
    // Scenario 11 needs the tunnel stopped first, so it only runs on request.
    grepInvert: process.env.E2E_NO_WEBHOOK ? undefined : /@no-webhook/,
    reporter: [['list'], ['json', { outputFile: 'results/results.json' }]],
    use: {
        baseURL: process.env.E2E_BASE_URL ?? 'http://web',
        trace: 'retain-on-failure',
        screenshot: 'only-on-failure',
    },
    projects: [
        { name: 'login', testMatch: /login\.setup\.ts/ },
        {
            name: 'e2e',
            testMatch: /\d+-.*\.spec\.ts/,
            dependencies: ['login'],
            use: { storageState: '.auth/demo.json' },
        },
    ],
});
