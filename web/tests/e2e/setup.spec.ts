import { expect, test, type Page } from '@playwright/test'
import { baseApi, makeVenue, signIn } from './mock-api'
import { mockVenueBackend, makeTable } from './mock-venue'

/** The SVG canvas is addressed in its own units: convert a normalized frame point to client pixels. */
async function clickAt(
  page: Page,
  testid: string,
  nx: number,
  ny: number,
  opts: { dbl?: boolean } = {},
) {
  const box = await page.getByTestId(testid).boundingBox()
  if (!box) throw new Error('canvas not visible')
  const x = box.x + box.width * nx
  const y = box.y + box.height * ny
  if (opts.dbl) await page.mouse.dblclick(x, y)
  else await page.mouse.click(x, y)
}

test.describe('T39 setup wizard (E01)', () => {
  test('device code → file camera → snapshot → two tables → two ROIs saved', async ({ page }) => {
    const api = baseApi('owner')
    api.state.venues = [makeVenue(1, { name: 'Chaikhana Abaya' })]
    mockVenueBackend(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/setup')

    // 1. device: one-time code is shown, status turns online by polling
    await expect(page.getByTestId('setup-step-1')).toHaveAttribute('aria-current', 'step')
    await page.getByTestId('device-name').fill('hv-edge-01')
    await page.getByTestId('setup-add-device').click()
    await expect(page.getByTestId('setup-activation-code')).toHaveText('K7M2QXPD')
    await expect(page.getByTestId('setup-command')).toContainText(
      'hv-edge activate --code K7M2QXPD',
    )
    await expect(page.getByTestId('device-status')).toContainText(/Онлайн/, { timeout: 15_000 })

    // 2. camera of type "file", check, snapshot
    await page.getByTestId('setup-step-2').click()
    await page.getByTestId('camera-name').fill('Зал-1')
    await page.getByTestId('camera-source').selectOption('file')
    await page.getByTestId('camera-file').fill('/data/videos/hall.mp4')
    await page.getByTestId('camera-submit').click()
    await expect(page.getByTestId('snapshot-request')).toBeVisible()
    await page.getByTestId('setup-camera-test').click()
    await expect(page.getByTestId('camera-test-result')).toContainText('1280×720', {
      timeout: 15_000,
    })
    await page.getByTestId('snapshot-request').click()
    await expect(page.getByTestId('snapshot-image')).toBeVisible({ timeout: 15_000 })
    expect(api.callsTo('POST', /\/cameras\/\d+\/snapshot$/)).toHaveLength(1)

    // 3. plan: add two tables with the button, save with bulk-layout
    await page.getByTestId('setup-step-3').click()
    await page.getByTestId('floorplan-add-table').click()
    await page.getByTestId('floorplan-add-table').click()
    await expect(page.getByTestId('fp-table-T01')).toBeVisible()
    await expect(page.getByTestId('fp-table-T02')).toBeVisible()
    await page.getByTestId('floorplan-save').click()
    await expect(page.getByTestId('floorplan-save')).toBeDisabled()
    expect(api.state.tables).toHaveLength(2)

    // 4. ROI: polygon per table, saved through PUT /cameras/{id}/rois
    await page.getByTestId('setup-step-4').click()
    await expect(page.getByTestId('roi-canvas')).toBeVisible()
    await expect(page.getByTestId('roi-missing')).toContainText('2')
    await page.getByTestId('roi-tool-polygon').click()
    for (const [x, y] of [
      [0.16, 0.36],
      [0.36, 0.36],
      [0.36, 0.64],
    ])
      await clickAt(page, 'roi-canvas', x, y)
    await clickAt(page, 'roi-canvas', 0.16, 0.64, { dbl: true })
    await expect(page.getByTestId('roi-poly-T01')).toBeVisible()
    await page.getByTestId('roi-tool-polygon').click()
    for (const [x, y] of [
      [0.55, 0.4],
      [0.75, 0.4],
      [0.75, 0.7],
    ])
      await clickAt(page, 'roi-canvas', x, y)
    await clickAt(page, 'roi-canvas', 0.55, 0.7, { dbl: true })
    await expect(page.getByTestId('roi-poly-T02')).toBeVisible()
    await expect(page.getByTestId('roi-missing')).toContainText('0')
    await page.getByTestId('roi-save').click()
    await expect(page.getByTestId('roi-save')).toBeDisabled()

    const cameraId = api.state.cameras[0].id
    const saved = api.state.rois[cameraId]
    expect(saved).toHaveLength(2)
    expect(saved[0].polygon).toHaveLength(4)
    for (const [x, y] of saved.flatMap((r: { polygon: number[][] }) => r.polygon)) {
      expect(x).toBeGreaterThanOrEqual(0)
      expect(x).toBeLessThanOrEqual(1)
      expect(y).toBeGreaterThanOrEqual(0)
      expect(y).toBeLessThanOrEqual(1)
    }
    expect(api.state.configVersion).toBeGreaterThan(1)
  })

  test('ROI with a self-intersecting polygon is flagged and cannot be saved', async ({ page }) => {
    const api = baseApi('owner')
    mockVenueBackend(api)
    api.state.devices = [
      {
        id: 7,
        venue_id: 1,
        name: 'edge',
        status: 'online',
        activated: true,
        activation_pending: false,
      },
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
    api.state.rois[11] = []
    api.state.snapshotAt['11'] = '2026-11-16T10:00:00Z'
    api.state.tables = [makeTable(1, 1), makeTable(2, 1, { number: 'T02' })]
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/setup?step=4')
    await page.getByTestId('roi-tool-polygon').click()
    // a bow-tie: 1-2-3-4 where edges 1-2 and 3-4 cross
    for (const [x, y] of [
      [0.2, 0.2],
      [0.5, 0.5],
      [0.5, 0.2],
    ])
      await clickAt(page, 'roi-canvas', x, y)
    await clickAt(page, 'roi-canvas', 0.2, 0.5, { dbl: true })
    // the invalid shape is refused with a message, nothing is added
    await expect(page.getByTestId('toast').first()).toBeVisible()
    await expect(page.getByTestId('roi-save')).toBeDisabled()
  })
})
