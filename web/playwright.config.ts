import { defineConfig, devices } from '@playwright/test';

// The addresses come from the check script; the stack is already running when the tests start.
export default defineConfig({
  testDir: 'e2e',
  globalSetup: './e2e/global-setup.ts',
  workers: 1,
  fullyParallel: false,
  retries: 0,
  forbidOnly: true,
  reporter: [['list']],
  timeout: 30_000,
  use: {
    baseURL: process.env.WEB_ORIGIN,
    ...devices['Desktop Chrome'],
  },
  projects: [
    // Everything that needs the API, and the set-up that leaves a signed-in browser for the project below.
    // A workspace with sources, in which the check script then stores comments.
    { name: 'comments-setup', testMatch: 'comments.setup.ts', use: { browserName: 'chromium' } },
    { name: 'chromium', testMatch: ['web.spec.ts', 'imports.spec.ts', 'comments.spec.ts', 'themes.spec.ts', 'investigations.spec.ts', 'ask.spec.ts', 'stopped.setup.ts'], use: { browserName: 'chromium' } },
    // Run by the check script after it has started the API with an invalid search setting.
    { name: 'search-setting', testMatch: 'search-setting.spec.ts', use: { browserName: 'chromium' } },
    // Run by the check script after it has stopped the API.
    { name: 'api-stopped', testMatch: 'stopped.spec.ts', use: { browserName: 'chromium' } },
  ],
});
