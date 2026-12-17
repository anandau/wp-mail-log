// @ts-check
const { defineConfig, devices } = require('@playwright/test');
require('dotenv').config({ path: 'tests/e2e/.env' });

module.exports = defineConfig({
    testDir: './tests/e2e/specs',
    globalSetup: './tests/e2e/global-setup.js',

    fullyParallel: false,
    workers: 1,
    retries: 1,

    reporter: [
        ['html', { outputFolder: 'playwright-report', open: 'never' }],
        ['json', { outputFile: 'test-results/results.json' }],
        ['list'],
    ],

    use: {
        baseURL: process.env.E2E_BASE_URL || 'http://wp-mail-log.local',
        storageState: 'tests/e2e/.auth/admin.json',

        screenshot: 'only-on-failure',
        video: 'retain-on-failure',
        trace: 'on-first-retry',
    },

    projects: [
        {
            name: 'chromium',
            use: { ...devices['Desktop Chrome'] },
        },
    ],
});
