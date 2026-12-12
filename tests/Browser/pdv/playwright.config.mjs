import { defineConfig } from '@playwright/test';

export default defineConfig({
    testDir: '.', testMatch: 'checkout.spec.mjs', workers: 1, retries: 0,
    timeout: 90_000, globalTimeout: 300_000,
    expect: { timeout: 15_000 },
    outputDir: '../../../test-results/pdv/artifacts',
    reporter: [['list'], ['html', { outputFolder: 'test-results/pdv/report', open: 'never' }]],
    use: {
        baseURL: process.env.PDV_TEST_URL, browserName: 'chromium',
        headless: true, viewport: { width: 1440, height: 900 },
        screenshot: 'only-on-failure', trace: 'retain-on-failure', video: 'retain-on-failure',
    },
});
