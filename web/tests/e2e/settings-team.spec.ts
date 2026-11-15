import { expect, test } from '@playwright/test'
import { baseApi, ok, signIn } from './mock-api'
import { mockSettings, mockTeam } from './mock-team'
import { mockVenueBackend } from './mock-venue'

test.describe('T43 settings', () => {
  test('threshold slider saves wait_threshold_sec through the save bar', async ({ page }) => {
    const api = baseApi('owner')
    mockSettings(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/settings?tab=thresholds')

    const slider = page.getByTestId('settings-threshold-wait')
    await expect(slider).toBeVisible()
    await expect(page.getByTestId('save-bar')).toHaveCount(0)
    await slider.fill('120')
    await expect(page.getByTestId('settings-threshold-wait-value')).toContainText('2')
    await page.getByTestId('save-bar-save').click()
    await expect.poll(() => api.state.settingsPatches?.length).toBe(1)
    expect(api.state.settingsPatches[0].thresholds.wait_threshold_sec).toBe(120)
    await expect(page.getByTestId('save-bar')).toHaveCount(0)

    // per-item reset returns to the default and makes the form dirty again
    await page.getByTestId('settings-threshold-wait-reset').click()
    await expect(slider).toHaveValue('300')
  })

  test('notification rules: toggle and edit', async ({ page }) => {
    const api = baseApi('manager')
    mockSettings(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/settings?tab=notifications')

    await expect(page.getByTestId('settings-rule-wait_exceeded')).toBeVisible()
    await page.getByTestId('settings-rule-cleaning_exceeded-active').click()
    await expect.poll(() => api.state.rules[1].is_active).toBe(false)

    await page.getByTestId('settings-rule-cleaning_exceeded-edit').click()
    await page.getByTestId('rule-threshold').fill('15')
    await page.getByTestId('rule-recipients-manager').click()
    await page.getByTestId('rule-save').click()
    await expect(page.getByTestId('settings-rule-modal')).toHaveCount(0)
    expect(api.state.rules[1].threshold_seconds).toBe(900)
    expect(api.state.rules[1].recipient_roles).toContain('manager')

    // device_offline has no venue-wide rule yet: it can be added
    await page.getByTestId('settings-rule-add').locator('summary').click()
    await page.getByTestId('settings-rule-add-long_stay').click()
    await page.getByTestId('rule-save').click()
    await expect(page.getByTestId('settings-rule-long_stay')).toBeVisible()
  })

  test('turning face blur off needs an explicit confirmation', async ({ page }) => {
    const api = baseApi('owner')
    mockSettings(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/settings?tab=privacy')

    await page.getByTestId('settings-blur-faces').click()
    await expect(page.getByTestId('settings-blur-confirm')).toBeVisible()
    await expect(page.getByTestId('confirm-ok')).toBeDisabled()
    await page.getByTestId('settings-blur-understood').check()
    await page.getByTestId('confirm-ok').click()
    await page.getByTestId('save-bar-save').click()
    await expect.poll(() => api.state.privacyPatches.length).toBe(1)
    expect(api.state.privacyPatches[0]).toMatchObject({
      blur_faces: false,
      confirm_responsibility: true,
    })
  })

  test('general tab saves the venue; devices tab lists cameras', async ({ page }) => {
    const api = baseApi('owner')
    mockSettings(api)
    api.state.devices = [
      {
        id: 7,
        venue_id: 1,
        name: 'hv-edge-01',
        status: 'online',
        agent_version: '1.0.0',
        last_heartbeat_at: '2026-11-16T10:00:00Z',
        clock_skew_alert: false,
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
        source_type: 'rtsp',
        rtsp_url_masked: 'rtsp://***@192.168.1.20/s',
        file_path: null,
        resolution: { w: 1280, h: 720 },
        fps_target: 3,
        status: 'online',
        last_frame_at: null,
        snapshot_url: null,
        snapshot_at: null,
      },
    ]
    api.on('PATCH', '/venues/{id}', ({ body }) => {
      api.state.venuePatch = body
      return ok({ ...api.state.venues[0], ...body })
    })
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/settings')
    await page.getByTestId('settings-venue-name').fill('Новое имя')
    await page.getByTestId('save-bar-save').click()
    await expect.poll(() => api.state.venuePatch?.name).toBe('Новое имя')

    await page.getByTestId('settings-tab-devices').click()
    await expect(page.getByTestId('settings-camera-11')).toContainText('Зал-1')
    await page.getByTestId('settings-camera-11-test').click()
    await expect.poll(() => api.callsTo('POST', /\/cameras\/11\/test$/).length).toBe(1)
  })
})

test.describe('T43 team and shifts', () => {
  test('invite by email, change a role, remove a member', async ({ page }) => {
    const api = baseApi('owner')
    mockTeam(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/team')

    await expect(page.getByTestId('team-member-2')).toContainText('Мадина Сеитова')
    await page.getByTestId('team-invite').click()
    await page.getByTestId('invite-contact').fill('new.waiter@demo.kz')
    await page.getByTestId('invite-role').selectOption('host')
    await page.getByTestId('invite-submit').click()
    await expect
      .poll(() => api.state.invitation)
      .toMatchObject({
        email: 'new.waiter@demo.kz',
        role: 'host',
        venue_id: 1,
      })

    await page.getByTestId('team-role-2').selectOption('manager')
    await expect.poll(() => api.state.members[1].role).toBe('manager')

    await page.getByTestId('team-remove-2').click()
    await page.getByTestId('confirm-ok').click()
    await expect(page.getByTestId('team-member-2')).toHaveCount(0)
  })

  test('phone invitation shows the link to hand over', async ({ page }) => {
    const api = baseApi('owner')
    mockTeam(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/team')
    await page.getByTestId('team-invite').click()
    await page.getByTestId('invite-via-phone').click()
    await page.getByTestId('invite-contact').fill('+77001112233')
    await page.getByTestId('invite-submit').click()
    await expect(page.getByTestId('invite-link')).toContainText('accept-invite?token=abc')
  })

  test('start a shift for a waiter and assign them to a zone', async ({ page }) => {
    const api = baseApi('manager')
    mockTeam(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/team?tab=shifts')

    await page.getByTestId('shift-user-select').selectOption({ label: 'Мадина Сеитова' })
    await page.getByTestId('shift-start').click()
    await expect(page.getByTestId('shift-row-20')).toBeVisible()

    await page.getByTestId('assign-20-zone-1').check()
    await page.getByTestId('assign-20-tables').click()
    await page.getByTestId('assign-20-table-T02').check({ force: true })
    await page.getByTestId('save-bar-save').click()
    await expect.poll(() => api.state.assignmentPuts.length).toBe(1)
    expect(api.state.assignmentPuts[0].items).toEqual([{ zone_id: 1 }, { table_id: 2 }])

    await page.getByTestId('shift-end-20').click()
    await expect(page.getByTestId('shift-row-20')).toHaveCount(0)
  })
})

test.describe('T43 organization', () => {
  test('shows the plan, usage meters and the plan comparison', async ({ page }) => {
    const api = baseApi('owner')
    api.on('PATCH', '/organization', ({ body }) => {
      api.state.orgPatch = body
      return ok({ id: 1, name: body.name })
    })
    mockVenueBackend(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/organization')
    await expect(page.getByTestId('organization-plan')).toContainText('Pro')
    await expect(page.getByTestId('organization-usage-cameras')).toContainText('2')
    await expect(page.getByTestId('plan-card-pro')).toBeVisible()
    await expect(page.getByTestId('plan-contact-network')).toHaveAttribute('href', /^mailto:/)
    await expect(page.getByTestId('invoices-empty')).toBeVisible()

    await page.getByTestId('organization-name').fill('Chaikhana Group')
    await page.getByTestId('organization-save').click()
    await expect.poll(() => api.state.orgPatch?.name).toBe('Chaikhana Group')
  })

  test('a waiter cannot open the team page (403)', async ({ page }) => {
    const api = baseApi('waiter')
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/team')
    await expect(page).toHaveURL(/\/403/)
  })
})
