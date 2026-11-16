import { defineConfig, devices } from '@playwright/test'

/**
 * E2E runs against the Vite dev server with the API mocked at the network layer (tests/e2e/mock-api.ts),
 * so the suite needs no backend. `PW_CHANNEL=chrome` uses a locally installed Chrome instead of the
 * bundled Chromium (`npx playwright install chromium`).
 */
const channel = process.env.PW_CHANNEL || undefined
// `E2E_PORT` lets two runs share a machine (dev server and, for the pwa project, `+1` for the preview)
const port = Number(process.env.E2E_PORT ?? 5174)
const previewPort = port + 1

export default defineConfig({
  testDir: './tests/e2e',
  // a run on a custom port keeps its artifacts apart, so parallel runs do not wipe each other's output
  outputDir: port === 5174 ? 'test-results' : `test-results-${port}`,
  fullyParallel: true,
  forbidOnly: !!process.env.CI,
  // the dev server is shared with whoever edits the sources (full reloads on HMR) and cold-compiles routes on demand:
  // generous assertion timeouts, a bounded worker count and one retry keep the suite deterministic
  retries: 1,
  workers: process.env.CI ? 2 : 4,
  expect: { timeout: 15_000 },
  timeout: 60_000,
  reporter: [['list']],
  use: {
    baseURL: process.env.E2E_BASE_URL ?? `http://127.0.0.1:${port}`,
    trace: 'retain-on-failure',
    channel,
    locale: 'ru-RU',
    timezoneId: 'Asia/Almaty',
  },
  projects: [
    {
      name: 'desktop',
      testIgnore: /(waiter.*|pwa)\.spec\.ts/,
      use: { ...devices['Desktop Chrome'], channel, viewport: { width: 1360, height: 860 } },
    },
    {
      name: 'mobile',
      testMatch: /waiter.*\.spec\.ts/,
      use: { ...devices['Pixel 7'], channel },
    },
    {
      // PWA installability is checked on the production build (the worker is not built in dev)
      name: 'pwa',
      testMatch: /pwa\.spec\.ts/,
      use: { ...devices['Desktop Chrome'], channel, baseURL: `http://127.0.0.1:${previewPort}` },
    },
  ],
  webServer: process.env.E2E_BASE_URL
    ? undefined
    : [
        {
          command: `npx vite --port ${port} --strictPort`,
          // a throw-away VAPID public key so the Web Push subscription path can be exercised
          env: {
            VITE_VAPID_PUBLIC_KEY:
              'BEl62iUYgUivxIkv69yViEuiBIa-Ib9-SkvMeAtA3LFgDzkrxZJjSgSnfckjBJuBkr3qBUYIHBQFLXYp5Nksh8U',
          },
          url: `http://127.0.0.1:${port}`,
          reuseExistingServer: !process.env.CI,
          timeout: 60_000,
        },
        {
          // production build served as-is: the service worker and manifest exist only there
          command: `npx vite build --outDir dist-e2e && npx vite preview --outDir dist-e2e --port ${previewPort} --strictPort`,
          url: `http://127.0.0.1:${previewPort}`,
          reuseExistingServer: !process.env.CI,
          timeout: 180_000,
        },
      ],
})
