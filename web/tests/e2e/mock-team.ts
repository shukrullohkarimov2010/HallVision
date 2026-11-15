import { fail, ok, paged, type MockApi } from './mock-api'
import { makeTable, mockVenueBackend } from './mock-venue'

export const RULE = (id: number, type: string, over: Record<string, unknown> = {}) => ({
  id,
  venue_id: 1,
  zone_id: null,
  type,
  threshold_seconds: 300,
  repeat_seconds: 180,
  max_repeats: 3,
  recipient_roles: ['waiter', 'host'],
  escalate_after_seconds: 600,
  escalate_roles: ['manager'],
  quiet_hours: null,
  is_active: true,
  ...over,
})

export function mockSettings(api: MockApi) {
  mockVenueBackend(api)
  api.state.privacy = { clips_enabled: true, blur_faces: true, clip_retention_days: 30 }
  api.state.rules = [
    RULE(1, 'wait_exceeded'),
    RULE(2, 'cleaning_exceeded', { threshold_seconds: 600 }),
  ]
  api.state.privacyPatches = []
  api.on('GET', '/venues/1/privacy', () => ok(api.state.privacy))
  api.on('PATCH', '/venues/1/privacy', ({ body }) => {
    api.state.privacyPatches.push(body)
    const { confirm_responsibility: c, ...rest } = body
    if (rest.blur_faces === false && c !== true)
      return fail(422, 'validation_failed', { confirm_responsibility: ['required'] })
    api.state.privacy = { ...api.state.privacy, ...rest }
    return ok(api.state.privacy)
  })
  api.on('GET', '/venues/1/notification-rules', () => paged(api.state.rules))
  api.on('PATCH', '/notification-rules/{id}', ({ params, body }) => {
    const r = api.state.rules.find((x: { id: number }) => x.id === Number(params.id))
    Object.assign(r, body)
    return ok(r)
  })
  api.on('POST', '/venues/1/notification-rules', ({ body }) => {
    const r = RULE(50, body.type, body)
    api.state.rules.push(r)
    return { status: 201, body: { data: r } }
  })
}

export function mockTeam(api: MockApi) {
  mockVenueBackend(api)
  api.state.zones = [
    { id: 1, venue_id: 1, name: 'Зал', type: 'hall', sort: 0 },
    { id: 2, venue_id: 1, name: 'Терраса', type: 'terrace', sort: 1 },
  ]
  api.state.tables = [
    makeTable(1, 1, { zone_id: 1 }),
    makeTable(2, 1, { number: 'T02', zone_id: 2 }),
  ]
  api.state.members = [
    {
      id: 1,
      user: { id: 1, name: 'Айдар Омаров', email: 'owner@demo.kz', phone: null },
      venue_id: null,
      role: 'owner',
      created_at: null,
    },
    {
      id: 2,
      user: { id: 20, name: 'Мадина Сеитова', email: 'madina@demo.kz', phone: null },
      venue_id: 1,
      role: 'waiter',
      created_at: null,
    },
  ]
  api.state.shifts = []
  api.state.assignmentPuts = []
  api.on('GET', '/team', () => paged(api.state.members))
  api.on('PATCH', '/team/{id}', ({ params, body }) => {
    const m = api.state.members.find((x: { id: number }) => x.id === Number(params.id))
    m.role = body.role
    return ok(m)
  })
  api.on('DELETE', '/team/{id}', ({ params }) => {
    api.state.members = api.state.members.filter((x: { id: number }) => x.id !== Number(params.id))
    return { status: 204 }
  })
  api.on('POST', '/invitations', ({ body }) => {
    api.state.invitation = body
    return {
      status: 201,
      body: {
        data: {
          id: 5,
          ...body,
          status: 'pending',
          ...(body.phone ? { accept_url: 'http://x/accept-invite?token=abc' } : {}),
        },
      },
    }
  })
  api.on('GET', '/venues/1/shifts', () => paged(api.state.shifts))
  api.on('POST', '/venues/1/shifts/start', ({ body }) => {
    const uid = body?.user_id ?? 1
    const m = api.state.members.find((x: { user: { id: number } }) => x.user.id === uid)
    const s = {
      id: 70 + uid,
      venue_id: 1,
      user: { id: uid, name: m.user.name },
      started_at: '2026-11-16T09:00:00Z',
      ended_at: null,
      is_active: true,
      assignments: [],
    }
    api.state.shifts.push(s)
    return { status: 201, body: { data: s } }
  })
  api.on('PUT', '/shifts/{id}/assignments', ({ params, body }) => {
    api.state.assignmentPuts.push({ id: Number(params.id), items: body.items })
    return ok(body.items)
  })
  api.on('POST', '/shifts/{id}/end', ({ params }) => {
    api.state.shifts = api.state.shifts.filter((s: { id: number }) => s.id !== Number(params.id))
    return ok({})
  })
}
