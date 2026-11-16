import { expect, test, type Page } from '@playwright/test'
import {
  authPayload,
  baseApi,
  fail,
  makeUser,
  makeVenue,
  ok,
  paged,
  signIn,
  type MockApi,
} from './mock-api'
import { emitSocket, fakeRealtime } from './mock-realtime'
import { makeTable, mockVenueBackend } from './mock-venue'

/**
 * 08 section 6 scenarios that no other spec covers. The stack is mocked at the network layer and the socket is an
 * in-page fake (see mock-realtime.ts), so the timings of the real system (20 s seat confirmation, 5 min wait,
 * 10 min offline) are replaced by the events the server would push after them:
 *   E02 / E03 / E05  the hall tile follows seated, waiting, serving, cleaning, free; the alert banner and the kiosk
 *                    sound button appear
 *   E07              a device_offline alert reaches the hall without touching any table
 *   E12              two organizations never see each other's data
 *   E13              the starter plan refuses a 5th camera with an upsell modal (API 402)
 * Already covered elsewhere: E01 setup.spec, E04 waiter.spec, E06 hall.spec, E08 settings-team.spec,
 * E09 analytics.spec, E10 events.spec, E11 auth.spec, E14 auth.spec.
 */

const iso = (ms = 0) => new Date(Date.now() + ms).toISOString().replace(/\.\d+Z$/, 'Z')

function mockHall(api: MockApi, venueId = 1, prefix = 'T') {
  api.state.tables = [
    makeTable(1, venueId, {
      number: `${prefix}01`,
      layout: { x: 100, y: 100, w: 120, h: 100, rotation: 0 },
    }),
    makeTable(2, venueId, {
      number: `${prefix}02`,
      layout: { x: 300, y: 100, w: 120, h: 100, rotation: 0 },
    }),
  ]
  api.on('GET', `/venues/${venueId}/hall-state`, () =>
    ok({
      tables: api.state.tables,
      summary: {},
      queue: null,
      next_free: null,
      devices: { online: 1, offline: 0 },
      server_time: iso(),
    }),
  )
  api.on('GET', `/venues/${venueId}/zones`, () => paged([]))
  api.on('GET', `/venues/${venueId}/tables`, () => paged(api.state.tables))
  api.on('GET', `/venues/${venueId}/events`, () => paged([]))
}

const tableUpdate = (api: MockApi, id: number, patch: Record<string, unknown>) => {
  const t = api.state.tables.find((x: { id: number }) => x.id === id)
  return { table: { ...t, ...patch }, event: { type: 'table.updated', id: 1 } }
}

const channels = (page: Page) =>
  page.evaluate(() => (window as unknown as { __hvChannels: string[] }).__hvChannels)

test.describe('E02 E03 E05 hall lifecycle', () => {
  test('seated, waiting (alert banner), serving, cleaning, free', async ({ page }) => {
    const api = baseApi('manager')
    mockHall(api)
    await fakeRealtime(page)
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/hall')
    const chan = 'org.1.venue.1.tables'
    await expect.poll(() => channels(page)).toContain(chan)
    await expect(page.getByTestId('hall-status-T02')).toHaveAttribute('data-status', 'free')

    // E02: guests sat down, the wait timer runs
    const since = iso(-30_000)
    await emitSocket(
      page,
      chan,
      'TableUpdated',
      tableUpdate(api, 2, {
        status: 'seated',
        status_since: since,
        timer: { type: 'wait', started_at: since, threshold_sec: 300, elapsed_sec: 30 },
        session: { id: 7, seated_at: since, guests: 3, first_service_at: null },
      }),
    )
    await expect(page.getByTestId('hall-status-T02')).toHaveAttribute('data-status', 'seated', {
      timeout: 3_000,
    })
    await expect(page.getByTestId('hall-timer-T02')).toBeVisible()
    await expect(page.getByTestId('alert-banner')).toHaveCount(0)

    // E03: nobody came for 5 minutes, the banner names the table
    await emitSocket(
      page,
      chan,
      'TableUpdated',
      tableUpdate(api, 2, {
        status: 'waiting',
        status_since: iso(),
        timer: { type: 'wait', started_at: iso(-301_000), threshold_sec: 300, elapsed_sec: 301 },
      }),
    )
    await expect(page.getByTestId('hall-status-T02')).toHaveAttribute('data-status', 'waiting')
    await expect(page.getByTestId('alert-banner')).toContainText('T02')

    // a waiter answered: serving, the banner goes away
    await emitSocket(
      page,
      chan,
      'TableUpdated',
      tableUpdate(api, 2, { status: 'serving', timer: null }),
    )
    await expect(page.getByTestId('hall-status-T02')).toHaveAttribute('data-status', 'serving')
    await expect(page.getByTestId('alert-banner')).toHaveCount(0)

    // E05: guests left, dishes remain: cleaning; "cleaned": free
    await emitSocket(
      page,
      chan,
      'TableUpdated',
      tableUpdate(api, 2, { status: 'cleaning', session: null }),
    )
    await expect(page.getByTestId('hall-status-T02')).toHaveAttribute('data-status', 'cleaning')
    await emitSocket(
      page,
      chan,
      'TableUpdated',
      tableUpdate(api, 2, { status: 'free', timer: null }),
    )
    await expect(page.getByTestId('hall-status-T02')).toHaveAttribute('data-status', 'free')
  })

  test('the kiosk shows the waiting banner with an enable-sound button', async ({ page }) => {
    const api = baseApi('manager')
    mockHall(api)
    api.state.tables[1] = {
      ...api.state.tables[1],
      status: 'waiting',
      status_since: iso(-310_000),
      timer: { type: 'wait', started_at: iso(-310_000), threshold_sec: 300, elapsed_sec: 310 },
    }
    await fakeRealtime(page)
    await api.attach(page)
    await signIn(page)
    await page.goto('/hall/1')
    await expect(page.getByTestId('alert-banner')).toContainText('T02')
    await expect(page.getByTestId('hallscreen-sound')).toBeEnabled()
  })
})

test.describe('E07 edge offline', () => {
  test('a device_offline alert reaches the hall and leaves the tables alone', async ({ page }) => {
    const api = baseApi('manager')
    mockHall(api)
    await fakeRealtime(page)
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/hall')
    await expect(page.getByTestId('hall-status-T01')).toHaveAttribute('data-status', 'free')
    await expect.poll(() => channels(page)).toContain('org.1.venue.1.alerts')

    await emitSocket(page, 'org.1.venue.1.alerts', 'AlertRaised', {
      notification: {
        id: 'n-off',
        type: 'device_offline',
        title: 'Нет связи с устройством hv-edge-01',
        body: 'Последний сигнал 10 мин назад',
        table_id: null,
        data: { alert_id: 'a-off', kind: 'alert', venue_id: 1, type: 'device_offline' },
        status: 'sent',
        sent_at: iso(),
        acknowledged_at: null,
        ack_action: null,
        repeat_no: 0,
      },
    })
    await expect(page.getByTestId('alert-banner')).toContainText('hv-edge-01')
    // after the replay the tables are as they were: no spurious waiting alerts
    await expect(page.getByTestId('alert-item')).toHaveCount(1)
    await expect(page.getByTestId('hall-status-T01')).toHaveAttribute('data-status', 'free')
    await expect(page.getByTestId('hall-status-T02')).toHaveAttribute('data-status', 'free')
  })
})

test.describe('E12 isolation', () => {
  for (const [org, venue, name, other] of [
    [1, 1, 'Alpha', 'Beta'],
    [2, 2, 'Beta', 'Alpha'],
  ] as const) {
    test(`owner of organization ${org} sees only ${name}`, async ({ page }) => {
      const api = baseApi('owner')
      api.state.venues = [makeVenue(venue, { name: `${name} Grill` })]
      mockHall(api, venue, name)
      api.on('GET', '/auth/me', () =>
        ok({
          ...authPayload('owner', `tok-${org}`),
          user: makeUser('owner', {
            memberships: [{ organization_id: org, venue_id: null, role: 'owner' }],
          }),
          organizations: [{ id: org, name: `${name} Group`, plan: 'pro', status: 'active' }],
        }),
      )
      // the other organization's venue exists, but the API answers 404 for it (tenant scope)
      const foreign = venue === 1 ? 2 : 1
      for (const path of ['', '/hall-state', '/zones', '/tables', '/events']) {
        api.on('GET', `/venues/${foreign}${path}`, () => fail(404, 'not_found'))
      }
      await fakeRealtime(page)
      await api.attach(page)
      await signIn(page, `tok-${org}`, org)
      await page.goto(`/venues/${venue}/hall`)
      await expect(page.getByTestId(`hall-table-${name}01`)).toBeVisible()

      // every call is scoped to the caller's own organization and never touches the foreign venue
      expect(api.calls.length).toBeGreaterThan(0)
      for (const c of api.calls) expect(c.headers['x-organization-id']).toBe(String(org))
      expect(api.calls.some((c) => c.path.startsWith(`/venues/${foreign}`))).toBe(false)

      // typing the other organization's venue id into the URL yields no foreign data
      await page.goto(`/venues/${foreign}/hall`)
      await expect(page.getByTestId(`hall-table-${other}01`)).toHaveCount(0)
      await expect(page.getByText(`${other} Grill`)).toHaveCount(0)
    })
  }
})

test.describe('E13 plan limits', () => {
  test('the starter plan adding a 5th camera gets the upsell modal (API 402)', async ({ page }) => {
    const api = baseApi('owner')
    api.state.venues = [makeVenue(1, { name: 'Chaikhana Abaya' })]
    mockVenueBackend(api)
    api.on('POST', '/venues/1/cameras', () => ({
      status: 402,
      body: {
        error: {
          code: 'plan_limit_reached',
          message: 'plan_limit_reached',
          details: { limit: 4, current: 4, resource: 'cameras' },
        },
      },
    }))
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/setup')

    await page.getByTestId('device-name').fill('hv-edge-01')
    await page.getByTestId('setup-add-device').click()
    await expect(page.getByTestId('device-status')).toContainText(/Онлайн/, { timeout: 15_000 })
    await page.getByTestId('setup-step-2').click()
    await page.getByTestId('camera-name').fill('Зал-5')
    await page.getByTestId('camera-source').selectOption('file')
    await page.getByTestId('camera-file').fill('/data/videos/hall.mp4')
    await page.getByTestId('camera-submit').click()

    await expect(page.getByTestId('plan-modal')).toBeVisible()
    await expect(page.getByTestId('plan-modal')).toContainText('4')
    await expect(page.getByTestId('plan-cta')).toBeVisible()
    expect(api.callsTo('POST', /\/venues\/1\/cameras$/)).toHaveLength(1)
  })
})
