import { expect as baseExpect, test, type Page } from '@playwright/test'
import { baseApi, BUSINESS_LIMITS, fail, ok, paged, signIn, type MockApi } from './mock-api'
import { makeTable } from './mock-venue'

// ECharts and the lazy route chunk are slow to compile on a cold dev server (and while other suites run)
const expect = baseExpect.configure({ timeout: 20_000 })

/**
 * T41 acceptance (07-build-plan): charts render on `demo:history`-shaped data, the export downloads a file, and a
 * feature closed by the plan shows the upsell. The API is mocked (tests/e2e/mock-api.ts).
 */

/** 24 hourly buckets of the day before, Almaty is UTC+5. */
const buckets = Array.from({ length: 24 }, (_, h) =>
  new Date(Date.UTC(2026, 10, 15, h - 5)).toISOString().replace(/\.\d+Z$/, 'Z'),
)
const wave = (h: number) => Math.max(0.05, Math.min(0.95, Math.sin(((h - 9) / 14) * Math.PI)))

function mockAnalytics(api: MockApi): void {
  api.state.tables = [makeTable(1, 1), makeTable(2, 1, { number: 'T02' })]
  api.on('GET', '/venues/1/hall-state', () =>
    ok({
      tables: api.state.tables,
      summary: { free: 2, seated: 0, waiting: 0, serving: 0, cleaning: 0, reserved: 0, unknown: 0 },
      queue: null,
      next_free: null,
      devices: { online: 1, offline: 0 },
      server_time: new Date().toISOString().replace(/\.\d+Z$/, 'Z'),
    }),
  )
  api.on('GET', '/venues/1/zones', () =>
    paged([{ id: 5, venue_id: 1, name: 'Терраса', type: 'terrace', sort: 1 }]),
  )
  api.on('GET', '/venues/1/tables', () => paged(api.state.tables))
  api.on('GET', '/venues/1/events', () => paged([]))
  api.on('GET', '/venues/1/sessions', () =>
    paged([
      {
        id: 1,
        table_id: 1,
        table_number: 'T01',
        seated_at: buckets[12],
        first_service_at: null,
        left_at: null,
        closed_at: null,
        is_open: false,
        guests_peak: 3,
        wait_seconds: 240,
        service_seconds: 1800,
        elapsed_seconds: 2000,
      },
    ]),
  )
  api.on('GET', '/analytics/occupancy', ({ query }) => {
    ;(api.state.occupancyQueries ??= []).push(Object.fromEntries(query))
    return ok({
      series: buckets.map((b, h) => ({
        bucket: b,
        occupancy: Math.round(wave(h) * 100) / 100,
        occupied_tables: Math.round(wave(h) * 8 * 10) / 10,
        guests_present_max: Math.round(wave(h) * 30),
      })),
      peak: { bucket: buckets[19], occupancy: 0.92 },
      avg_occupancy: 0.48,
    })
  })
  api.on('GET', '/analytics/hourly-profile', () =>
    ok({
      matrix: Array.from({ length: 7 * 14 }, (_, i) => ({
        dow: 1 + Math.floor(i / 14),
        hour: 10 + (i % 14),
        occupancy: Math.round(wave(10 + (i % 14)) * 100) / 100,
      })),
    }),
  )
  api.on('GET', '/analytics/waiting', () =>
    ok({
      avg_sec: 210,
      p50_sec: 180,
      p90_sec: 420,
      exceeded_share: 0.12,
      exceeded_count: 9,
      series: buckets.map((b, h) => ({
        bucket: b,
        avg_sec: 120 + h * 5,
        p90_sec: 300 + h * 6,
        exceeded_count: h % 3,
        sessions: 4,
      })),
      reaction: { avg_sec: 38, p90_sec: 95 },
    }),
  )
  api.on('GET', '/analytics/turnover', () =>
    ok({
      sessions: 210,
      avg_stay_sec: 3900,
      avg_cleaning_sec: 240,
      avg_idle_sec: 120,
      turns_per_table: 3.4,
      by_table: [
        { table_id: 1, number: 'T01', sessions: 12, avg_stay_sec: 3600 },
        { table_id: 2, number: 'T02', sessions: 9, avg_stay_sec: 4200 },
      ],
    }),
  )
  api.on('GET', '/analytics/flow', () =>
    ok({
      in_total: 420,
      series: buckets.map((b, h) => ({
        bucket: b,
        in: Math.round(wave(h) * 20),
        out: Math.round(wave(h) * 18),
        present_max: 10,
        queue_max: 2,
      })),
      queue: { avg_len: 2.1, max_len: 9, avg_wait_min: 6 },
    }),
  )
  api.on('GET', '/analytics/waiters', () =>
    ok({
      waiters: [
        {
          user: { id: 7, name: 'Диляра' },
          alerts_received: 40,
          alerts_accepted: 38,
          response_avg_sec: 35,
          response_p90_sec: 80,
          sessions_served: 30,
          false_alarms: 1,
        },
        {
          user: { id: 8, name: 'Тимур' },
          alerts_received: 20,
          alerts_accepted: 10,
          response_avg_sec: 70,
          response_p90_sec: 150,
          sessions_served: 18,
          false_alarms: 3,
        },
      ],
    }),
  )
  api.on('GET', '/analytics/forecast', () =>
    ok({
      tables: [
        {
          table_id: 1,
          number: 'T01',
          status: 'serving',
          predicted_free_at: new Date(Date.now() + 15 * 60_000).toISOString(),
          minutes_left: 15,
          method: 'statistical',
        },
      ],
      next_free: null,
      flow_next_hours: Array.from({ length: 6 }, (_, i) => ({
        hour: new Date(Date.now() + (i + 1) * 3_600_000).toISOString(),
        expected_occupancy: 0.5 + i * 0.05,
        expected_guests_in: 20,
      })),
    }),
  )
  api.on('GET', '/analytics/export', ({ query }) => ({
    headers: {
      'content-disposition': `attachment; filename="${query.get('type')}_${query.get('from')}_${query.get('to')}.${query.get('format')}"`,
    },
    body: 'bucket,occupancy\n2026-11-15T13:00:00Z,0.72\n',
  }))
}

/** A canvas that ECharts has actually painted into (non-zero size), not just the empty container. */
async function expectChart(page: Page, testid: string): Promise<void> {
  const canvas = page.getByTestId(testid).locator('canvas').first()
  await expect(canvas).toBeVisible()
  await expect
    .poll(async () => (await canvas.boundingBox())?.height ?? 0, { timeout: 20_000 })
    .toBeGreaterThan(100)
}

function setPlan(api: MockApi, limits: Record<string, unknown>): void {
  api.on('GET', '/organization', () =>
    ok({
      id: 1,
      name: 'Demo Cafe',
      slug: 'demo-cafe',
      status: 'active',
      plan: { id: 1, code: 'starter', name: 'Starter', limits: { ...BUSINESS_LIMITS, ...limits } },
      trial_ends_at: null,
      settings: {},
      usage: { venues: 1, cameras: 2, tables: 8 },
    }),
  )
}

test.describe('T41 dashboard and analytics', () => {
  test.describe.configure({ timeout: 90_000 })
  test('dashboard shows KPIs and the occupancy chart', async ({ page }) => {
    const api = baseApi('owner')
    mockAnalytics(api)
    await api.attach(page)
    await signIn(page)

    await page.goto('/dashboard')
    await expect(page.getByTestId('kpi-occupancy-value')).toHaveText('48%')
    await expect(page.getByTestId('kpi-wait-value')).not.toHaveText('—')
    await expect(page.getByTestId('kpi-guests-value')).toHaveText('420')
    await expectChart(page, 'analytics-occupancy-chart')
    await expect(page.getByTestId('dashboard-alerts')).toBeVisible()
    await expect(page.getByTestId('dashboard-devices')).toBeVisible()
  })

  test('occupancy: line chart and the weekday x hour heatmap render', async ({ page }) => {
    const api = baseApi('owner')
    mockAnalytics(api)
    await api.attach(page)
    await signIn(page)

    await page.goto('/venues/1/analytics/occupancy')
    await expect(page.getByTestId('analytics-kpi-avg-value')).toHaveText('48%')
    await expect(page.getByTestId('analytics-kpi-peak-value')).toHaveText('92%')
    await expectChart(page, 'analytics-occupancy-chart')
    await expectChart(page, 'analytics-heatmap')

    // switching the range reloads with the venue-local dates, granularity follows the range length
    await page.getByTestId('range-30d').click()
    await expect
      .poll(() => (api.state.occupancyQueries as Record<string, string>[]).at(-1)?.granularity)
      .toBe('day')
    await page.getByTestId('range-yesterday').click()
    await expect
      .poll(() => (api.state.occupancyQueries as Record<string, string>[]).at(-1)?.granularity)
      .toBe('hour')
  })

  test('every section renders its charts and tables', async ({ page }) => {
    const api = baseApi('owner')
    mockAnalytics(api)
    await api.attach(page)
    await signIn(page)

    await page.goto('/venues/1/analytics/occupancy')
    await page.getByTestId('analytics-tab-waiting').click()
    await expect(page).toHaveURL(/analytics\/waiting$/)
    await expect(page.getByTestId('analytics-waiting')).toBeVisible()
    await expectChart(page, 'analytics-waiting-chart')

    await page.getByTestId('analytics-tab-turnover').click()
    await expect(page.getByTestId('analytics-turnover')).toBeVisible()
    await expectChart(page, 'analytics-turnover-chart')

    await page.getByTestId('analytics-tab-flow').click()
    await expect(page.getByTestId('analytics-kpi-in-value')).toHaveText('420')
    await expectChart(page, 'analytics-flow-chart')

    await page.getByTestId('analytics-tab-waiters').click()
    await expect(page.getByTestId('waiter-row-7')).toContainText('Диляра')
    await page.getByTestId('waiters-sort-name').click()
    await expect(
      page.getByTestId('waiters-sort-name').locator('xpath=ancestor::th'),
    ).toHaveAttribute('aria-sort', 'ascending')

    await page.getByTestId('analytics-tab-forecast').click()
    await expectChart(page, 'analytics-forecast-chart')
  })

  test('export downloads a file for the chosen type, format and period', async ({ page }) => {
    const api = baseApi('owner')
    mockAnalytics(api)
    await api.attach(page)
    await signIn(page)

    await page.goto('/venues/1/analytics/occupancy')
    await page.getByTestId('analytics-export').click()
    await page.getByTestId('export-type').selectOption('waiting')
    await page.getByTestId('export-format').selectOption('xlsx')
    const [download] = await Promise.all([
      page.waitForEvent('download'),
      page.getByTestId('export-download').click(),
    ])
    expect(download.suggestedFilename()).toMatch(
      /^waiting_\d{4}-\d{2}-\d{2}_\d{4}-\d{2}-\d{2}\.xlsx$/,
    )
    const call = api.callsTo('GET', /\/analytics\/export$/).at(-1)
    expect(call?.query.get('venue_id')).toBe('1')
    expect(call?.query.get('type')).toBe('waiting')
    expect(call?.query.get('format')).toBe('xlsx')
  })

  test('a feature closed by the plan shows the upsell', async ({ page }) => {
    const api = baseApi('owner')
    mockAnalytics(api)
    setPlan(api, { waiter_kpi: false, forecast: false })
    await api.attach(page)
    await signIn(page)

    await page.goto('/venues/1/analytics/waiters')
    await expect(page.getByTestId('plan-upsell')).toBeVisible()
    await expect(page.getByTestId('plan-cta')).toBeVisible()
    expect(api.callsTo('GET', /\/analytics\/waiters$/)).toHaveLength(0)

    await page.getByTestId('analytics-tab-forecast').click()
    await expect(page.getByTestId('plan-upsell')).toBeVisible()
    expect(api.callsTo('GET', /\/analytics\/forecast$/)).toHaveLength(0)

    // the open sections keep working
    await page.getByTestId('analytics-tab-occupancy').click()
    await expect(page.getByTestId('plan-upsell')).toBeHidden()
    await expectChart(page, 'analytics-occupancy-chart')
  })

  test('a period beyond the plan history shows the hint, an empty period the illustration', async ({
    page,
  }) => {
    const api = baseApi('owner')
    mockAnalytics(api)
    api.on('GET', '/analytics/waiting', () => fail(402, 'plan_limit_reached'))
    api.on('GET', '/analytics/turnover', () =>
      ok({
        sessions: 0,
        avg_stay_sec: null,
        avg_cleaning_sec: null,
        avg_idle_sec: null,
        turns_per_table: 0,
        by_table: [],
      }),
    )
    await api.attach(page)
    await signIn(page)

    await page.goto('/venues/1/analytics/waiting')
    await expect(page.getByTestId('analytics-history-limit')).toBeVisible()
    await page.getByTestId('analytics-tab-turnover').click()
    await expect(page.getByTestId('analytics-empty')).toBeVisible()
  })

  test('a host sees only occupancy and forecast and cannot export', async ({ page }) => {
    const api = baseApi('host')
    mockAnalytics(api)
    await api.attach(page)
    await signIn(page)

    await page.goto('/venues/1/analytics/occupancy')
    await expect(page.getByTestId('analytics-tab-occupancy')).toBeVisible()
    await expect(page.getByTestId('analytics-tab-forecast')).toBeVisible()
    await expect(page.getByTestId('analytics-tab-waiting')).toHaveCount(0)
    await expect(page.getByTestId('analytics-tab-waiters')).toHaveCount(0)
    await expect(page.getByTestId('analytics-export')).toHaveCount(0)
    await expectChart(page, 'analytics-occupancy-chart')
  })
})
