import { authPayload, fail, ok, paged, type MockApi } from './mock-api'

export const ORGS = [
  {
    id: 1,
    name: 'Demo Cafe',
    slug: 'demo-cafe',
    status: 'active',
    plan: { id: 2, code: 'pro' },
    trial_ends_at: null,
    suspended_at: null,
    venues_count: 2,
    members_count: 7,
    created_at: '2026-10-01T10:00:00Z',
  },
  {
    id: 2,
    name: 'Chaikhana Group',
    slug: 'chaikhana-group',
    status: 'trial',
    plan: { id: 1, code: 'starter' },
    trial_ends_at: '2026-11-25T10:00:00Z',
    suspended_at: null,
    venues_count: 1,
    members_count: 3,
    created_at: '2026-11-10T10:00:00Z',
  },
]

export const DEVICES = [
  {
    id: 5,
    venue_id: 3,
    organization_id: 1,
    name: 'hv-edge-01',
    status: 'online',
    agent_version: '1.0.2',
    model_version: 'yolox-s 1.0.0',
    config_version: 7,
    last_heartbeat_at: '2026-11-16T10:00:00Z',
    clock_skew_ms: 40,
    clock_skew_alert: false,
    metrics: { cpu_pct: 41.5, mem_pct: 55, temp_c: 62, outbox_size: 3 },
    activated: true,
    activation_pending: false,
    activation_expires_at: null,
  },
  {
    id: 6,
    venue_id: 4,
    organization_id: 2,
    name: 'hv-edge-02',
    status: 'offline',
    agent_version: '1.0.1',
    model_version: null,
    config_version: 2,
    last_heartbeat_at: '2026-11-16T08:00:00Z',
    clock_skew_ms: null,
    clock_skew_alert: false,
    metrics: {},
    activated: true,
    activation_pending: false,
    activation_expires_at: null,
  },
]

/** Super-admin API (docs/03 §9) plus the impersonation round trip: the token `imp-token` answers /auth/me as the owner. */
export function mockAdmin(api: MockApi): void {
  api.state.orgs = ORGS.map((o) => ({ ...o }))
  api.state.orgPatches = [] as unknown[]
  api.state.commands = [] as unknown[]
  api.state.impersonated = [] as number[]
  api.state.auditLogs = [] as unknown[]
  api.on('GET', '/auth/me', ({ headers }) =>
    headers.authorization === 'Bearer imp-token'
      ? ok({
          ...authPayload('owner', 'imp-token'),
          user: { ...authPayload('owner').user, id: 20, name: 'Мадина Сеитова' },
        })
      : ok(authPayload(api.state.role)),
  )
  api.on('GET', '/admin/organizations', ({ query }) => {
    const q = (query.get('q') ?? '').toLowerCase()
    const status = query.get('status')
    return paged(
      api.state.orgs.filter(
        (o: { name: string; status: string }) =>
          (!q || o.name.toLowerCase().includes(q)) && (!status || o.status === status),
      ),
    )
  })
  api.on('PATCH', '/admin/organizations/{id}', ({ params, body }) => {
    api.state.orgPatches.push({ id: Number(params.id), ...body })
    const o = api.state.orgs.find((x: { id: number }) => x.id === Number(params.id))
    Object.assign(
      o,
      body,
      body.plan_id
        ? { plan: { id: body.plan_id, code: body.plan_id === 2 ? 'pro' : 'starter' } }
        : {},
    )
    return ok(o)
  })
  api.on('GET', '/admin/edge-devices', ({ query }) => {
    const status = query.get('status')
    return paged(DEVICES.filter((d) => !status || d.status === status))
  })
  api.on('GET', '/admin/edge-devices/{id}/metrics', ({ params }) => {
    const d = DEVICES.find((x) => x.id === Number(params.id))
    if (!d) return fail(404, 'not_found')
    return ok({
      id: d.id,
      organization_id: d.organization_id,
      venue_id: d.venue_id,
      status: d.status,
      last_heartbeat_at: d.last_heartbeat_at,
      agent_version: d.agent_version,
      model_version: d.model_version,
      config_version: d.config_version,
      clock_skew_ms: d.clock_skew_ms,
      ip: '10.0.0.5',
      metrics: { ...d.metrics, disk_free_gb: 120.5, uptime_sec: 86400 },
      cameras: [{ id: 11, name: 'Зал-1', status: 'online', last_frame_at: '2026-11-16T10:00:00Z' }],
    })
  })
  api.on('POST', '/admin/edge-devices/{id}/commands', ({ params, body }) => {
    api.state.commands.push({ id: Number(params.id), type: body.type })
    return { status: 202, body: { data: { command_id: 9, type: body.type, status: 'pending' } } }
  })
  api.on('GET', '/admin/stats', () =>
    ok({
      organizations: { total: 12, trial: 4, active: 7, suspended: 1, cancelled: 0 },
      venues: 15,
      devices: { total: 14, online: 11, offline: 2, pending: 1, disabled: 0 },
      cameras: 40,
      events_last_24h: 18234,
      queues: { broadcasts: 0, notifications: 3, observations: 1200, default: 0 },
      server_time: '2026-11-16T10:00:00Z',
    }),
  )
  api.on('POST', '/admin/impersonate/{user}', ({ params }) => {
    api.state.impersonated.push(Number(params.user))
    api.state.auditLogs.unshift({
      id: 900 + api.state.auditLogs.length,
      action: 'admin.impersonate',
      subject_type: 'App\\Models\\User',
      subject_id: Number(params.user),
      user: { id: 99, name: 'Root Admin' },
      before: null,
      after: { admin_id: 99, expires_at: '2026-11-16T10:30:00Z' },
      ip: '127.0.0.1',
      created_at: '2026-11-16T10:00:00Z',
    })
    return {
      status: 201,
      body: {
        data: {
          token: 'imp-token',
          expires_at: '2026-11-16T10:30:00Z',
          user: { id: 20, name: 'Мадина Сеитова', email: 'madina@demo.kz' },
          impersonated_by: { id: 99, name: 'Root Admin' },
        },
      },
    }
  })
  api.on('GET', '/audit-logs', ({ query }) => {
    const action = query.get('action')
    api.state.auditQueries = [
      ...(api.state.auditQueries ?? []),
      Object.fromEntries(query.entries()),
    ]
    return ok(
      api.state.auditLogs.filter((l: { action: string }) => !action || l.action === action),
      { page: 1, per_page: 30, total: api.state.auditLogs.length, last_page: 1 },
    )
  })
}

export function aiReport(id: number, over: Record<string, unknown> = {}) {
  return {
    id,
    venue_id: 1,
    period_type: 'daily',
    period_start: '2026-11-15',
    period_end: '2026-11-15',
    language: 'ru',
    text: 'Загрузка 62%, ожидание 3 мин.',
    structured: {
      highlights: ['Пик загрузки 91% в 14:00.', 'Среднее ожидание 3:30.'],
      problems: ['В 19:00 девять тревог ожидания подряд.'],
      recommendations: ['Добавить официанта на террасу с 19:00.', 'Пересмотреть порог ожидания.'],
    },
    model: null,
    created_at: '2026-11-16T05:00:00Z',
    ...over,
  }
}
