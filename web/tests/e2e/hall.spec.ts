import { expect, test, type Page } from '@playwright/test'
import { baseApi, ok, paged, signIn, type MockApi } from './mock-api'
import { makeTable } from './mock-venue'

/**
 * T40 acceptance (07-build-plan): a TableUpdated event changes the tile within 3 s; losing the WebSocket shows
 * the "no connection" indicator and switches to polling of hall-state. The realtime transport is replaced with an
 * in-page fake through the `window.__HV_REALTIME__` test hook (src/realtime/echo.ts).
 */
async function fakeRealtime(page: Page): Promise<void> {
  await page.addInitScript(() => {
    type Fn = (p: unknown) => void
    const handlers: Record<string, Record<string, Fn[]>> = {}
    const listeners = new Set<(s: string) => void>()
    let state = 'connected'
    const w = window as unknown as Record<string, unknown>
    w.__hvChannels = [] as string[]
    w.__HV_REALTIME__ = () => ({
      channel(name: string) {
        ;(w.__hvChannels as string[]).push(name)
        return {
          on(event: string, fn: Fn) {
            ;((handlers[name] ??= {})[event] ??= []).push(fn)
          },
          onError() {},
          leave() {
            delete handlers[name]
          },
        }
      },
      onState(fn: (s: string) => void) {
        listeners.add(fn)
        return () => listeners.delete(fn)
      },
      state: () => state,
      disconnect() {},
    })
    w.__hvEmit = (channel: string, event: string, payload: unknown) =>
      (handlers[channel]?.[event] ?? []).forEach((f) => f(payload))
    w.__hvSetState = (s: string) => {
      state = s
      listeners.forEach((f) => f(s))
    }
  })
}

const emit = (page: Page, channel: string, event: string, payload: unknown) =>
  page.evaluate(
    ([c, e, p]) =>
      (window as unknown as { __hvEmit: (c: string, e: string, p: unknown) => void }).__hvEmit(
        c,
        e,
        p,
      ),
    [channel, event, payload] as const,
  )
const setSocket = (page: Page, s: string) =>
  page.evaluate(
    (v) => (window as unknown as { __hvSetState: (s: string) => void }).__hvSetState(v),
    s,
  )

function seated(t: ReturnType<typeof makeTable>, startedAt: string) {
  return {
    ...t,
    status: 'seated',
    status_since: startedAt,
    timer: { type: 'wait', started_at: startedAt, threshold_sec: 300, elapsed_sec: 30 },
    session: { id: 77, seated_at: startedAt, guests: 3, first_service_at: null },
  }
}

function mockHall(api: MockApi): void {
  api.state.tables = [
    makeTable(1, 1, { layout: { x: 100, y: 100, w: 120, h: 100, rotation: 0 } }),
    makeTable(2, 1, { number: 'T02', layout: { x: 300, y: 100, w: 120, h: 100, rotation: 0 } }),
  ]
  api.state.hallCalls = 0
  api.state.statusCalls = [] as unknown[]
  api.on('GET', '/venues/1/hall-state', () => {
    api.state.hallCalls++
    const counts: Record<string, number> = {
      free: 0,
      seated: 0,
      waiting: 0,
      serving: 0,
      cleaning: 0,
      reserved: 0,
      unknown: 0,
    }
    for (const t of api.state.tables) counts[t.status]++
    return ok({
      tables: api.state.tables,
      summary: counts,
      queue: null,
      next_free: null,
      devices: { online: 1, offline: 0 },
      server_time: new Date().toISOString().replace(/\.\d+Z$/, 'Z'),
    })
  })
  api.on('GET', '/venues/1/zones', () => paged([]))
  api.on('GET', '/venues/1/tables', () => paged(api.state.tables))
  api.on('GET', '/venues/1/events', () => paged([]))
  api.on('PATCH', '/tables/{id}/status', ({ params, body }) => {
    api.state.statusCalls.push({ id: Number(params.id), ...body })
    const t = api.state.tables.find((x: { id: number }) => x.id === Number(params.id))
    Object.assign(t, { status: body.status, timer: null, session: null })
    return ok(t)
  })
}

test.describe('live hall map (T40)', () => {
  test('a TableUpdated event changes the tile within 3 s', async ({ page }) => {
    const api = baseApi('manager')
    mockHall(api)
    await api.attach(page)
    await fakeRealtime(page)
    await signIn(page)

    await page.goto('/venues/1/hall')
    await expect(page.getByTestId('hall-status-T01')).toHaveAttribute('data-status', 'free')
    await expect
      .poll(() =>
        page.evaluate(() => (window as unknown as { __hvChannels: string[] }).__hvChannels),
      )
      .toContain('org.1.venue.1.tables')

    const startedAt = new Date(Date.now() - 30_000).toISOString().replace(/\.\d+Z$/, 'Z')
    await emit(page, 'org.1.venue.1.tables', 'TableUpdated', {
      table: seated(api.state.tables[0], startedAt),
      event: { type: 'table.seated', id: 1 },
    })

    await expect(page.getByTestId('hall-status-T01')).toHaveAttribute('data-status', 'seated', {
      timeout: 3_000,
    })
    await expect(page.getByTestId('hall-timer-T01')).toBeVisible()
    await expect(page.getByTestId('connection-indicator')).toBeHidden()
  })

  test('losing the socket shows the indicator and polls hall-state; reconnecting reloads', async ({
    page,
  }) => {
    const api = baseApi('manager')
    mockHall(api)
    await api.attach(page)
    await fakeRealtime(page)
    await signIn(page)

    await page.goto('/venues/1/hall')
    await expect(page.getByTestId('hall-status-T02')).toHaveAttribute('data-status', 'free')

    await setSocket(page, 'disconnected')
    await expect(page.getByTestId('connection-indicator')).toBeVisible()

    // meanwhile the table changes on the server; the next poll (every 10 s) brings it in
    const calls = api.state.hallCalls
    api.state.tables[1] = {
      ...api.state.tables[1],
      status: 'waiting',
      status_since: new Date().toISOString().replace(/\.\d+Z$/, 'Z'),
    }
    await expect.poll(() => api.state.hallCalls, { timeout: 13_000 }).toBeGreaterThan(calls)
    await expect(page.getByTestId('hall-status-T02')).toHaveAttribute('data-status', 'waiting')

    const before = api.state.hallCalls
    await setSocket(page, 'connected')
    await expect(page.getByTestId('connection-indicator')).toBeHidden()
    await expect.poll(() => api.state.hallCalls).toBeGreaterThan(before)
  })

  test('the drawer changes the status by hand', async ({ page }) => {
    const api = baseApi('manager')
    mockHall(api)
    await api.attach(page)
    await fakeRealtime(page)
    await signIn(page)

    await page.goto('/venues/1/hall')
    await page.getByTestId('hall-table-T01').first().click()
    await expect(page.getByTestId('hall-drawer')).toBeVisible()
    await page.getByTestId('hall-action-cleaning').click()

    await expect.poll(() => api.state.statusCalls.length).toBe(1)
    expect(api.state.statusCalls[0]).toMatchObject({ id: 1, status: 'cleaning' })
    await expect(page.getByTestId('hall-status-T01')).toHaveAttribute('data-status', 'cleaning')
  })
})

test.describe('hall screen kiosk (T40)', () => {
  test('shows a new alert in the banner and hides it locally on accept', async ({ page }) => {
    const api = baseApi('manager')
    mockHall(api)
    await api.attach(page)
    await fakeRealtime(page)
    await signIn(page)

    await page.goto('/hall/1')
    await expect(page.getByTestId('hallscreen')).toBeVisible()
    await expect
      .poll(() =>
        page.evaluate(() => (window as unknown as { __hvChannels: string[] }).__hvChannels),
      )
      .toContain('org.1.venue.1.alerts')

    await emit(page, 'org.1.venue.1.alerts', 'AlertRaised', {
      notification: {
        id: 'n-1',
        type: 'wait_exceeded',
        title: 'Стол T02: нужен официант',
        body: 'Гости ждут 5 мин. Зона: Зал',
        table_id: 2,
        data: {
          alert_id: 'a-1',
          kind: 'alert',
          table_id: 2,
          table_number: 'T02',
          venue_id: 1,
          type: 'wait_exceeded',
        },
        status: 'sent',
        sent_at: null,
        acknowledged_at: null,
        ack_action: null,
        repeat_no: 0,
      },
    })
    await expect(page.getByTestId('alert-banner')).toContainText('T02')

    await page.getByTestId('alert-accept').first().click()
    await expect(page.getByTestId('alert-item')).toHaveCount(0)
    expect(api.callsTo('POST', /service-started/)).toHaveLength(0) // the kiosk never starts service itself
  })
})
