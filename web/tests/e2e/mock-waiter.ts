import { ok, paged, type MockApi } from './mock-api'
import { makeTable } from './mock-venue'

export const seated = (n: number, number: string, zone: number) =>
  makeTable(n, 1, {
    number,
    zone_id: zone,
    status: 'seated',
    status_since: new Date(Date.now() - 90_000).toISOString(),
    timer: {
      type: 'wait',
      started_at: new Date(Date.now() - 90_000).toISOString(),
      threshold_sec: 300,
      elapsed_sec: 90,
    },
    session: {
      id: 70 + n,
      seated_at: new Date(Date.now() - 90_000).toISOString(),
      guests: 2,
      first_service_at: null,
    },
  })

export const alertRow = (over: Record<string, unknown> = {}) => ({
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
    deep_link: '/waiter/tables/2',
  },
  status: 'sent',
  sent_at: new Date().toISOString(),
  acknowledged_at: null,
  ack_action: null,
  repeat_no: 0,
  ...over,
})

export function mockWaiter(api: MockApi, opts: { assignments?: boolean } = {}) {
  api.state.tables = [
    seated(1, 'T01', 1),
    seated(2, 'T02', 2),
    makeTable(3, 1, {
      number: 'T03',
      zone_id: 2,
      status: 'cleaning',
      timer: {
        type: 'cleaning',
        started_at: new Date(Date.now() - 60_000).toISOString(),
        threshold_sec: 600,
        elapsed_sec: 60,
      },
    }),
  ]
  api.state.notifications = [] as ReturnType<typeof alertRow>[]
  api.state.acks = [] as unknown[]
  api.state.serviceCalls = [] as number[]
  api.state.cleanedCalls = [] as number[]
  api.state.pushTokens = [] as unknown[]
  api.state.shift = opts.assignments
    ? {
        id: 71,
        venue_id: 1,
        user: { id: 1, name: 'Айдар Омаров' },
        started_at: new Date(Date.now() - 3_600_000).toISOString(),
        ended_at: null,
        is_active: true,
        assignments: [{ id: 1, user_id: 1, zone_id: 2, table_id: null }],
      }
    : null
  api.on('GET', '/venues/1/hall-state', () =>
    ok({
      tables: api.state.tables,
      summary: {},
      queue: null,
      next_free: null,
      devices: { online: 1, offline: 0 },
      server_time: new Date().toISOString().replace(/\.\d+Z$/, 'Z'),
    }),
  )
  api.on('GET', '/venues/1/zones', () =>
    paged([
      { id: 1, venue_id: 1, name: 'Зал', type: 'hall', sort: 0 },
      { id: 2, venue_id: 1, name: 'Терраса', type: 'terrace', sort: 1 },
    ]),
  )
  api.on('GET', '/venues/1/shifts', () => paged(api.state.shift ? [api.state.shift] : []))
  api.on('POST', '/venues/1/shifts/start', () => {
    api.state.shift = {
      id: 72,
      venue_id: 1,
      user: { id: 1, name: 'Айдар Омаров' },
      started_at: new Date().toISOString(),
      ended_at: null,
      is_active: true,
      assignments: [],
    }
    return { status: 201, body: { data: api.state.shift } }
  })
  api.on('POST', '/shifts/{id}/end', () => {
    api.state.shift = null
    return ok({})
  })
  api.on('GET', '/notifications', () => paged(api.state.notifications))
  api.on('POST', '/notifications/{id}/ack', ({ params, body }) => {
    api.state.acks.push({ id: params.id, ...body })
    const n = api.state.notifications.find((x: { id: string }) => x.id === params.id)
    if (n) Object.assign(n, { acknowledged_at: new Date().toISOString(), ack_action: body.action })
    return ok({
      id: params.id,
      acknowledged_at: new Date().toISOString(),
      ack_action: body.action,
      response_seconds: 12,
    })
  })
  api.on('POST', '/tables/{id}/service-started', ({ params }) => {
    api.state.serviceCalls.push(Number(params.id))
    const t = api.state.tables.find((x: { id: number }) => x.id === Number(params.id))
    Object.assign(t, { status: 'serving', timer: null })
    return ok(t)
  })
  api.on('POST', '/tables/{id}/cleaned', ({ params }) => {
    api.state.cleanedCalls.push(Number(params.id))
    const t = api.state.tables.find((x: { id: number }) => x.id === Number(params.id))
    Object.assign(t, { status: 'free', timer: null })
    return ok(t)
  })
  api.on('GET', '/analytics/waiters', () =>
    ok({
      waiters: [
        {
          user: { id: 1, name: 'Айдар Омаров' },
          alerts_received: 6,
          alerts_accepted: 5,
          response_avg_sec: 42,
          response_p90_sec: 90,
          sessions_served: 9,
          false_alarms: 1,
        },
      ],
    }),
  )
  api.on('POST', '/devices/push-token', ({ body }) => {
    api.state.pushTokens.push(body)
    return {
      status: 201,
      body: { data: { id: 1, platform: 'web', device_name: body.device_name } },
    }
  })
}
