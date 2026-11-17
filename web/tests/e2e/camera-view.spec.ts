import { expect, test } from '@playwright/test'
import { baseApi, ok, paged, signIn, type MockApi } from './mock-api'
import { makeTable, mockVenueBackend } from './mock-venue'

/**
 * The camera tab of the hall page: the latest frame of a camera with the marked tables outlined and tagged in
 * their live status. Only roles that manage the venue's devices see the tab. The API is mocked.
 */
const ago = (s: number) => new Date(Date.now() - s * 1000).toISOString().replace(/\.\d+Z$/, 'Z')

function mockHallWithCamera(api: MockApi, opts: { rois?: boolean } = {}): void {
  mockVenueBackend(api)
  api.state.tables = [
    makeTable(1, 1, {
      status: 'waiting',
      status_since: ago(400),
      timer: { type: 'wait', started_at: ago(400), threshold_sec: 300, elapsed_sec: 400 },
    }),
    makeTable(2, 1, { number: 'T02' }),
  ]
  api.state.cameras = [
    {
      id: 11,
      venue_id: 1,
      edge_device_id: 7,
      name: 'Зал-1',
      source_type: 'file',
      rtsp_url_masked: null,
      file_path: '/x.mp4',
      resolution: { w: 1280, h: 720 },
      fps_target: 3,
      status: 'online',
      last_frame_at: null,
      snapshot_url: null,
      snapshot_at: null,
    },
  ]
  api.state.rois[11] =
    opts.rois === false
      ? []
      : [
          {
            table_id: 1,
            polygon: [
              [0.16, 0.36],
              [0.36, 0.36],
              [0.36, 0.64],
              [0.16, 0.64],
            ],
          },
          {
            table_id: 2,
            polygon: [
              [0.55, 0.3],
              [0.8, 0.3],
              [0.8, 0.6],
              [0.55, 0.6],
            ],
          },
        ]
  api.state.snapshotAt['11'] = '2026-11-16T10:00:00Z'
  api.on('GET', '/venues/1/hall-state', () => {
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
}

test.describe('hall camera view', () => {
  test('shows the camera frame with the tables in their live status', async ({ page }) => {
    const api = baseApi('manager')
    mockHallWithCamera(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/hall')
    await page.getByTestId('hall-view-camera').click()

    await expect(page.getByTestId('camera-view')).toBeVisible()
    await expect(page.getByTestId('camera-table-T01')).toHaveAttribute('data-status', 'waiting')
    await expect(page.getByTestId('camera-table-T02')).toHaveAttribute('data-status', 'free')
    await expect(page.getByTestId('camera-frame-time')).toContainText(/\d\d:\d\d:\d\d/)
  })

  test('refresh asks the device for a new frame and shows the newer one', async ({ page }) => {
    const api = baseApi('manager')
    mockHallWithCamera(api)
    let requested = 0
    api.on('POST', '/cameras/{id}/snapshot', ({ params }) => {
      requested++
      api.state.snapshotAt[params.id] = '2026-11-16T10:05:00Z'
      return { status: 202, body: { data: { command_id: 1, type: 'snapshot', status: 'pending' } } }
    })
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/hall')
    await page.getByTestId('hall-view-camera').click()
    await expect(page.getByTestId('camera-table-T01')).toBeVisible()

    await page.getByTestId('camera-refresh').click()
    await expect.poll(() => requested).toBe(1)
    await expect(page.getByTestId('camera-frame-time')).toContainText('15:05', { timeout: 15_000 })
  })

  test('a marker opens the table drawer', async ({ page }) => {
    const api = baseApi('owner')
    mockHallWithCamera(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/hall')
    await page.getByTestId('hall-view-camera').click()
    await page.getByTestId('camera-table-T01').click()
    await expect(page.getByTestId('hall-drawer')).toBeVisible()
  })

  test('tables that are not marked on the camera give a way to mark them', async ({ page }) => {
    const api = baseApi('manager')
    mockHallWithCamera(api, { rois: false })
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/hall')
    await page.getByTestId('hall-view-camera').click()
    await expect(page.getByTestId('empty-state')).toBeVisible()
    await expect(page.getByTestId('camera-table-T01')).toHaveCount(0)
  })

  test('a host has no camera tab (the picture shows the hall itself)', async ({ page }) => {
    const api = baseApi('host')
    mockHallWithCamera(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/hall')
    await expect(page.getByTestId('hall-view-plan')).toBeVisible()
    await expect(page.getByTestId('hall-view-camera')).toHaveCount(0)
  })
})
