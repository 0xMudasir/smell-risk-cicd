// @ts-check
const { defineConfig, devices } = require('@playwright/test');

// The stack must already be running: docker compose up -d --build --wait
module.exports = defineConfig({
  testDir: './tests',
  // The tests share one prediction history, so they run one after another.
  workers: 1,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 1 : 0,
  reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
  use: {
    baseURL: process.env.BASE_URL ?? 'http://localhost:8080',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  projects: [{ name: 'chromium', use: { ...devices['Desktop Chrome'] } }],
});
