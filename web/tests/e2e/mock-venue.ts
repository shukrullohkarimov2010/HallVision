import { fail, ok, paged, type MockApi } from './mock-api'

/** A grey "camera frame" as a data URI, so `<img>`/`<image>` load without a storage host. */
export const SNAPSHOT_URL =
  'data:image/svg+xml;utf8,' +
  encodeURIComponent(
    '<svg xmlns="http://www.w3.org/2000/svg" width="1280" height="720"><rect width="1280" height="720" fill="#334155"/><rect x="200" y="260" width="260" height="200" fill="#475569"/><rect x="700" y="300" width="260" height="200" fill="#475569"/></svg>',
  )

interface Dev {
  id: number
  venue_id: number
  name: string
  status: string
  activated: boolean
  activation_pending: boolean
  activation_code?: string
  [k: string]: unknown
}

/**
 * Venue-level endpoints used by the setup wizard (devices, cameras, zones, tables, ROI, settings).
 * State lives in `api.state` so tests can read what was saved.
 */
export function mockVenueBackend(api: MockApi, venueId = 1): void {
  const s = api.state
  s.devices = s.devices ?? []
  s.cameras = s.cameras ?? []
  s.zones = s.zones ?? []
  s.tables = s.tables ?? []
  s.rois = s.rois ?? {} // camera id -> [{table_id, polygon}]
  s.areas = s.areas ?? {}
  s.snapshotAt = s.snapshotAt ?? {}
  s.devicePolls = 0
  s.nextId = s.nextId ?? 100

  const id = () => ++s.nextId
  const base = `/venues/${venueId}`

  api.on('GET', `${base}/edge-devices`, () => paged(s.devices))
  api.on('POST', `${base}/edge-devices`, ({ body }) => {
    const device: Dev = {
      id: id(),
      venue_id: venueId,
      name: body.name,
      status: 'pending',
      agent_version: null,
      model_version: null,
      config_version: 1,
      last_heartbeat_at: null,
      clock_skew_ms: null,
      clock_skew_alert: false,
      metrics: {},
      activated: false,
      activation_pending: true,
      activation_expires_at: '2026-11-17T10:00:00Z',
      activation_code: 'K7M2QXPD',
    }
    s.devices.push(device)
    return { status: 201, body: { data: device } }
  })
  api.on('GET', '/edge-devices/{id}', ({ params }) => {
    const d = s.devices.find((x: Dev) => x.id === Number(params.id))
    if (!d) return fail(404, 'not_found')
    s.devicePolls++
    // the agent "activates" after the second poll
    if (s.devicePolls >= 2 && d.status === 'pending') {
      d.status = 'online'
      d.activated = true
      d.activation_pending = false
      d.agent_version = '1.0.0'
      d.last_heartbeat_at = '2026-11-16T10:00:00Z'
    }
    const { activation_code: _code, ...rest } = d
    void _code
    return ok(rest)
  })
  api.on('DELETE', '/edge-devices/{id}', ({ params }) => {
    s.devices = s.devices.filter((x: Dev) => x.id !== Number(params.id))
    return { status: 204 }
  })

  api.on('GET', `${base}/cameras`, () => paged(s.cameras))
  api.on('POST', `${base}/cameras`, ({ body }) => {
    const camera = {
      id: id(),
      venue_id: venueId,
      edge_device_id: body.edge_device_id,
      name: body.name,
      source_type: body.source_type,
      rtsp_url_masked: body.source_type === 'rtsp' ? 'rtsp://***@192.168.1.20/stream1' : null,
      file_path: body.file_path ?? null,
      resolution: { w: null, h: null },
      fps_target: body.fps_target,
      status: 'unknown',
      last_frame_at: null,
      snapshot_url: null,
      snapshot_at: null,
    }
    s.cameras.push(camera)
    s.rois[camera.id] = []
    s.areas[camera.id] = []
    return { status: 201, body: { data: camera } }
  })
  api.on('GET', '/cameras/{id}', ({ params }) => {
    const c = s.cameras.find((x: { id: number }) => x.id === Number(params.id))
    return c ? ok(c) : fail(404, 'not_found')
  })
  api.on('POST', '/cameras/{id}/test', ({ params }) => {
    const c = s.cameras.find((x: { id: number }) => x.id === Number(params.id))
    if (c) {
      c.status = 'online'
      c.resolution = { w: 1280, h: 720 }
      c.last_frame_at = '2026-11-16T10:00:05Z'
    }
    return {
      status: 202,
      body: { data: { command_id: id(), type: 'test_camera', status: 'pending' } },
    }
  })
  api.on('POST', '/cameras/{id}/snapshot', ({ params }) => {
    s.snapshotAt[params.id] = '2026-11-16T10:01:00Z'
    return {
      status: 202,
      body: { data: { command_id: id(), type: 'snapshot', status: 'pending' } },
    }
  })
  api.on('GET', '/cameras/{id}/snapshot', ({ params }) =>
    s.snapshotAt[params.id]
      ? ok({ url: SNAPSHOT_URL, taken_at: s.snapshotAt[params.id] })
      : fail(404, 'not_found'),
  )
  api.on('GET', '/cameras/{id}/rois', ({ params }) => ok(s.rois[params.id] ?? []))
  api.on('PUT', '/cameras/{id}/rois', ({ params, body }) => {
    s.rois[params.id] = body.items
    s.configVersion = (s.configVersion ?? 1) + 1
    return ok(body.items)
  })
  api.on('GET', '/cameras/{id}/areas', ({ params }) => ok(s.areas[params.id] ?? []))
  api.on('PUT', '/cameras/{id}/areas', ({ params, body }) => {
    s.areas[params.id] = body.items.map((a: object, i: number) => ({ id: 500 + i, ...a }))
    return ok(s.areas[params.id])
  })

  api.on('GET', `${base}/zones`, () => paged(s.zones))
  api.on('POST', `${base}/zones`, ({ body }) => {
    const zone = {
      id: id(),
      venue_id: venueId,
      name: body.name,
      type: body.type,
      sort: body.sort ?? 0,
    }
    s.zones.push(zone)
    return { status: 201, body: { data: zone } }
  })
  api.on('DELETE', '/zones/{id}', ({ params }) => {
    s.zones = s.zones.filter((z: { id: number }) => z.id !== Number(params.id))
    return { status: 204 }
  })

  api.on('GET', `${base}/tables`, () => paged(s.tables))
  api.on('POST', `${base}/tables`, ({ body }) => {
    if (s.tables.some((t: { number: string }) => t.number === body.number))
      return fail(422, 'validation_failed', { number: ['taken'] })
    const table = makeTable(id(), venueId, body)
    s.tables.push(table)
    return { status: 201, body: { data: table } }
  })
  api.on('POST', `${base}/tables/bulk-layout`, ({ body }) => {
    for (const item of body.items) {
      const t = s.tables.find((x: { id: number }) => x.id === item.id)
      if (t) t.layout = item.layout
    }
    s.bulkLayouts = (s.bulkLayouts ?? 0) + 1
    return ok(s.tables)
  })
  api.on('PATCH', '/tables/{id}', ({ params, body }) => {
    const t = s.tables.find((x: { id: number }) => x.id === Number(params.id))
    if (!t) return fail(404, 'not_found')
    Object.assign(t, body)
    return ok(t)
  })
  api.on('DELETE', '/tables/{id}', ({ params }) => {
    s.tables = s.tables.filter((x: { id: number }) => x.id !== Number(params.id))
    return { status: 204 }
  })

  api.on('GET', `${base}/settings`, () => ok(s.settings ?? api.state.venues[0].settings))
  api.on('PATCH', `${base}/settings`, ({ body }) => {
    s.settings = { ...(s.settings ?? api.state.venues[0].settings), ...body }
    s.settingsPatches = [...(s.settingsPatches ?? []), body]
    return ok(s.settings)
  })
}

export function makeTable(tid: number, venueId: number, over: Record<string, unknown> = {}) {
  return {
    id: tid,
    venue_id: venueId,
    zone_id: null,
    number: `T0${tid}`,
    seats: 4,
    kind: 'table',
    status: 'free',
    status_since: '2026-11-16T09:00:00Z',
    timer: null,
    session: null,
    soon_free: false,
    predicted_free_at: null,
    layout: { x: 100, y: 100, w: 80, h: 80, rotation: 0 },
    is_active: true,
    ...over,
  }
}
