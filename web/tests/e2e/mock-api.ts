import type { Page, Route } from '@playwright/test'

/**
 * In-memory API double for Playwright (the suite runs without a backend).
 * Mirrors the response envelopes of docs/03-api.md: `{data, meta}` and `{error:{code,message,details}}`.
 * Handlers are matched newest-first, so tests may override defaults with `api.on()`.
 * A handler that returns `undefined` falls through to the next matching one.
 */
export interface Req {
  method: string
  path: string
  params: Record<string, string>
  query: URLSearchParams
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  body: any
  headers: Record<string, string>
}
export type Reply =
  { status?: number; body?: unknown; headers?: Record<string, string> } | undefined
type Handler = (req: Req) => Reply | Promise<Reply>

export const ok = (data: unknown, meta?: unknown): Reply => ({
  body: { data, ...(meta ? { meta } : {}) },
})
export const fail = (
  status: number,
  code: string,
  details: Record<string, string[]> = {},
): Reply => ({
  status,
  body: { error: { code, message: code, details } },
})
export const paged = <T>(items: T[], page = 1, perPage = 100): Reply =>
  ok(items, { page, per_page: perPage, total: items.length, last_page: 1 })

export class MockApi {
  readonly calls: Req[] = []
  private handlers: { method: string; re: RegExp; keys: string[]; fn: Handler }[] = []
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  state: Record<string, any> = {}

  on(method: string, pattern: string, fn: Handler): this {
    const keys: string[] = []
    const re = new RegExp(
      '^' +
        pattern.replace(/\{(\w+)\}/g, (_m, k: string) => {
          keys.push(k)
          return '([^/]+)'
        }) +
        '$',
    )
    this.handlers.unshift({ method: method.toUpperCase(), re, keys, fn })
    return this
  }

  callsTo(method: string, re: RegExp): Req[] {
    return this.calls.filter((c) => c.method === method.toUpperCase() && re.test(c.path))
  }

  async attach(page: Page): Promise<void> {
    await page.route(/\/(api\/v1|broadcasting)\//, (route) => this.dispatch(route))
  }

  private async dispatch(route: Route): Promise<void> {
    const request = route.request()
    const url = new URL(request.url())
    const path = url.pathname.replace(/^\/api\/v1/, '')
    let body: unknown
    try {
      body = request.postDataJSON()
    } catch {
      body = null
    }
    const method = request.method().toUpperCase()
    const base: Req = {
      method,
      path,
      params: {},
      query: url.searchParams,
      body,
      headers: request.headers(),
    }
    this.calls.push(base)
    for (const h of this.handlers) {
      if (h.method !== method) continue
      const m = h.re.exec(path)
      if (!m) continue
      const params: Record<string, string> = {}
      h.keys.forEach((k, i) => (params[k] = decodeURIComponent(m[i + 1])))
      const reply = await h.fn({ ...base, params })
      if (!reply) continue
      await route.fulfill({
        status: reply.status ?? 200,
        contentType: 'application/json',
        headers: reply.headers,
        body: reply.status === 204 ? undefined : JSON.stringify(reply.body ?? {}),
      })
      return
    }
    await route.fulfill({
      status: 404,
      contentType: 'application/json',
      body: JSON.stringify({
        error: { code: 'not_found', message: `unmocked ${method} ${path}`, details: {} },
      }),
    })
  }
}

/* ------------------------------ fixtures ------------------------------ */

export const WORKING_HOURS = Object.fromEntries(
  ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'].map((d) => [d, [['10:00', '23:00']]]),
)

export const THRESHOLDS = {
  seat_confirm_sec: 20,
  leave_confirm_sec: 120,
  free_confirm_sec: 30,
  serve_confirm_sec: 5,
  wait_threshold_sec: 300,
  cleaning_sla_sec: 600,
  long_stay_sec: 7200,
  unknown_after_sec: 60,
  manual_hold_sec: 300,
}

export const BUSINESS_LIMITS = {
  max_venues: 5,
  max_cameras: 20,
  max_tables: 200,
  history_days: 365,
  ai_reports: true,
  api_access: false,
  clips: true,
  forecast: true,
  waiter_kpi: true,
}

export function makeVenue(id = 1, over: Record<string, unknown> = {}) {
  return {
    id,
    organization_id: 1,
    name: 'Chaikhana Demo',
    address: 'ул. Абая 1',
    city: 'Алматы',
    country: 'KZ',
    timezone: 'Asia/Almaty',
    locale: 'ru',
    status: 'active',
    working_hours: WORKING_HOURS,
    settings: {
      thresholds: THRESHOLDS,
      staff_detection: {
        mode: 'both',
        uniform_hsv: { h: [100, 130], s: [80, 255], v: [40, 255] },
        min_ratio: 0.25,
      },
      use_tableware: true,
      notifications: { quiet_hours: null },
      onboarded_at: '2026-11-01T10:00:00Z',
    },
    privacy: { clips_enabled: true, blur_faces: true, clip_retention_days: 30 },
    created_at: '2026-11-01T10:00:00Z',
    ...over,
  }
}

export type TestRole = 'owner' | 'manager' | 'host' | 'waiter' | 'installer'
export function makeUser(role: TestRole | 'super', over: Record<string, unknown> = {}) {
  return {
    id: role === 'super' ? 99 : 1,
    name: role === 'super' ? 'Root Admin' : 'Айдар Омаров',
    email: `${role}@demo.kz`,
    phone: null,
    locale: 'ru',
    is_super_admin: role === 'super',
    two_factor_enabled: false,
    memberships: role === 'super' ? [] : [{ organization_id: 1, venue_id: null, role }],
    ...over,
  }
}

export function authPayload(role: TestRole | 'super', token = 'tok-1') {
  return {
    token,
    user: makeUser(role),
    organizations:
      role === 'super' ? [] : [{ id: 1, name: 'Demo Cafe', plan: 'pro', status: 'active' }],
    requires_two_factor: false,
  }
}

/** Seeds localStorage so a page starts signed in without going through the login form. */
export async function signIn(page: Page, token = 'tok-1', org = 1): Promise<void> {
  await page.addInitScript(
    ([t, o]) => {
      localStorage.setItem('hv_token', t)
      localStorage.setItem('hv_org', o)
    },
    [token, String(org)] as const,
  )
}

/** Baseline: one org, one venue, auth endpoints. Tests add their own handlers on top. */
export function baseApi(role: TestRole | 'super' = 'owner'): MockApi {
  const api = new MockApi()
  api.state.role = role
  api.state.venues = [makeVenue(1)]
  api.on('GET', '/auth/me', () => ok(authPayload(api.state.role)))
  api.on('POST', '/auth/login', ({ body }) =>
    body?.password === 'wrong-password'
      ? fail(401, 'invalid_credentials')
      : ok(authPayload(api.state.role)),
  )
  api.on('POST', '/auth/logout', () => ({ status: 204 }))
  api.on('POST', '/auth/register', ({ body }) => {
    api.state.registered = body
    api.state.role = 'owner'
    api.state.venues = []
    return {
      status: 201,
      body: {
        data: {
          ...authPayload('owner'),
          user: makeUser('owner', { name: body.name, email: body.email }),
        },
      },
    }
  })
  api.on('GET', '/organization', () =>
    ok({
      id: 1,
      name: 'Demo Cafe',
      slug: 'demo-cafe',
      status: 'active',
      plan: { id: 3, code: 'pro', name: 'Pro', limits: BUSINESS_LIMITS },
      trial_ends_at: null,
      settings: {},
      usage: { venues: 1, cameras: 2, tables: 8 },
    }),
  )
  api.on('GET', '/venues', () => paged(api.state.venues))
  api.on('GET', '/venues/{id}', ({ params }) =>
    ok(api.state.venues.find((v: { id: number }) => v.id === Number(params.id))),
  )
  return api
}
