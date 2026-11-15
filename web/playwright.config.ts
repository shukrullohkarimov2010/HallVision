import { defineConfig, devices } from '@playwright/test'

/**
 * E2E runs against the Vite dev server with the API mocked at the network layer (tests/e2e/mock-api.ts),
 * so the suite needs no backend. `PW_CHANNEL=chrome` uses a locally installed Chrome instead of the
 * bundled Chromium (`npx playwright install chromium`).
 */
const channel = process.env.PW_CHANNEL || undefined

export default defineConfig({
  testDir: './tests/e2e',
  fullyParallel: true,
  forbidOnly: !!process.env.CI,
  retries: process.env.CI ? 1 : 0,
  reporter: [['list']],
  use: {
    baseURL: process.env.E2E_BASE_URL ?? 'http://127.0.0.1:5174',
    trace: 'retain-on-failure',
    channel,
    locale: 'ru-RU',
    timezoneId: 'Asia/Almaty',
  },
  projects: [
    {
      name: 'desktop',
      use: { ...devices['Desktop Chrome'], channel, viewport: { width: 1360, height: 860 } },
    },
    {
      name: 'mobile',
      testMatch: /waiter.*\.spec\.ts/,
      use: { ...devices['Pixel 7'], channel },
    },
  ],
  webServer: process.env.E2E_BASE_URL
    ? undefined
    : {
        command: 'npx vite --port 5174 --strictPort',
        url: 'http://127.0.0.1:5174',
        reuseExistingServer: !process.env.CI,
        timeout: 60_000,
      },
})
