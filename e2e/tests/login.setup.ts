import { test as setup } from '@playwright/test';
import { login, seededAccount } from './support';

setup('log in as the seeded demo user through the real login page', async ({ page }) => {
    await login(page, seededAccount('demo@example.com'));
    await page.context().storageState({ path: '.auth/demo.json' });
});
