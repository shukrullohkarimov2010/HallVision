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
      use: { ...devices['Desktop Chrome'], channel, baseURL: 'http://127.0.0.1:4175' },
    },
  ],
  webServer: process.env.E2E_BASE_URL
    ? undefined
    : [
        {
          command: 'npx vite --port 5174 --strictPort',
          // a throw-away VAPID public key so the Web Push subscription path can be exercised
          env: {
            VITE_VAPID_PUBLIC_KEY:
              'BEl62iUYgUivxIkv69yViEuiBIa-Ib9-SkvMeAtA3LFgDzkrxZJjSgSnfckjBJuBkr3qBUYIHBQFLXYp5Nksh8U',
          },
          url: 'http://127.0.0.1:5174',
          reuseExistingServer: !process.env.CI,
          timeout: 60_000,
        },
        {
          // production build served as-is: the service worker and manifest exist only there
          command:
            'npx vite build --outDir dist-e2e && npx vite preview --outDir dist-e2e --port 4175 --strictPort',
          url: 'http://127.0.0.1:4175',
          reuseExistingServer: !process.env.CI,
          timeout: 180_000,
        },
      ],
})
