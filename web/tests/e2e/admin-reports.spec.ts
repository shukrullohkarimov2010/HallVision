import { expect, test } from '@playwright/test'
import { aiReport, mockAdmin } from './mock-admin'
import { baseApi, BUSINESS_LIMITS, fail, ok, paged, signIn, type MockApi } from './mock-api'

/** T46 acceptance: the super admin sees organizations and devices; impersonation shows the banner and is audited. */
test.describe('T46 super-admin panel', () => {
  test('organizations: search, edit status and plan', async ({ page }) => {
    const api = baseApi('super')
    mockAdmin(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/admin')

    await expect(page).toHaveURL(/\/admin\/organizations/)
    await expect(page.getByTestId('admin-org-1')).toContainText('Demo Cafe')
    await expect(page.getByTestId('admin-org-2')).toContainText('Chaikhana Group')

    await page.getByTestId('admin-org-search').fill('chaikhana')
    await expect(page.getByTestId('admin-org-1')).toHaveCount(0)
    await expect(page.getByTestId('admin-org-2')).toBeVisible()

    await page.getByTestId('admin-org-2-edit').click()
    await page.getByTestId('admin-org-edit-status').selectOption('active')
    await page.getByTestId('admin-org-edit-plan').selectOption({ label: 'Pro' })
    await page.getByTestId('admin-org-save').click()
    await expect
      .poll(() => api.state.orgPatches)
      .toMatchObject([{ id: 2, status: 'active', plan_id: 2 }])
    await expect(page.getByTestId('admin-org-2')).toContainText('Pro')
  })

  test('devices: list, metrics drawer and a command', async ({ page }) => {
    const api = baseApi('super')
    mockAdmin(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/admin/devices')

    await expect(page.getByTestId('admin-device-5')).toContainText('hv-edge-01')
    await expect(page.getByTestId('admin-device-5')).toContainText('1.0.2')
    await expect(page.getByTestId('admin-device-6')).toContainText('hv-edge-02')

    await page.getByTestId('admin-device-status').selectOption('offline')
    await expect(page.getByTestId('admin-device-5')).toHaveCount(0)
    await page.getByTestId('admin-device-status').selectOption('')

    await page.getByTestId('admin-device-5').click()
    await expect(page.getByTestId('admin-device-metrics')).toContainText('41,5')
    await expect(page.getByTestId('admin-device-drawer')).toContainText('Зал-1')
    await page.getByTestId('admin-cmd-refresh_config').click()
    await expect.poll(() => api.state.commands).toEqual([{ id: 5, type: 'refresh_config' }])
  })

  test('stats page shows the system numbers', async ({ page }) => {
    const api = baseApi('super')
    mockAdmin(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/admin/stats')
    await expect(page.getByTestId('admin-stat-orgs')).toContainText('12')
    await expect(page.getByTestId('admin-stat-devices')).toContainText('11')
    await expect(page.getByTestId('admin-queues')).toContainText('observations')
  })

  test('impersonation: banner, the audit trail, and the way back', async ({ page }) => {
    const api = baseApi('super')
    mockAdmin(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/admin/organizations')

    await page.getByTestId('admin-org-1-impersonate').click()
    await page.getByTestId('admin-impersonate-user').fill('20')
    await page.getByTestId('admin-impersonate-go').click()

    await expect(page.getByTestId('impersonation-banner')).toContainText('Мадина Сеитова')
    await expect(page.getByTestId('impersonation-until')).toBeVisible()
    expect(api.state.impersonated).toEqual([20])
    expect(await page.evaluate(() => localStorage.getItem('hv_token'))).toBe('imp-token')

    // the organization owner sees the sign-in in the audit log
    await page.getByTestId('nav-audit').click()
    await expect(page.getByTestId('audit-row-admin.impersonate')).toContainText('Root Admin')
    await page.getByTestId('audit-row-admin.impersonate').getByRole('button').click()
    await expect(page.getByTestId('audit-row-admin.impersonate')).toContainText('admin_id')

    await page.getByTestId('impersonation-stop').click()
    await expect(page).toHaveURL(/\/admin\/organizations/)
    expect(await page.evaluate(() => localStorage.getItem('hv_token'))).toBe('tok-1')
    await expect(page.getByTestId('impersonation-banner')).toHaveCount(0)
  })

  test('a non-admin cannot open /admin (403)', async ({ page }) => {
    const api = baseApi('owner')
    await api.attach(page)
    await signIn(page)
    await page.goto('/admin/stats')
    await expect(page).toHaveURL(/\/403/)
  })
})

function mockReports(api: MockApi) {
  api.state.reports = [
    aiReport(2, { period_start: '2026-11-15', period_end: '2026-11-15' }),
    aiReport(1, {
      period_start: '2026-11-14',
      period_end: '2026-11-14',
      model: 'llm-x',
      structured: null,
      text: 'Простой текст отчёта.',
    }),
  ]
  api.state.generated = [] as unknown[]
  api.on('GET', '/ai-reports', ({ query }) => {
    expect(query.get('venue_id')).toBe('1')
    const type = query.get('period_type')
    return paged(
      api.state.reports.filter((r: { period_type: string }) => !type || r.period_type === type),
    )
  })
  api.on('POST', '/ai-reports/generate', ({ body }) => {
    api.state.generated.push(body)
    if (api.state.generated.length > 1) return fail(429, 'rate_limited')
    const r = aiReport(3, {
      period_start: body.period_start,
      period_end: body.period_start,
      period_type: body.period_type,
    })
    api.state.reports.unshift(r)
    return { status: 201, body: { data: r } }
  })
}

test.describe('T46 AI reports', () => {
  test('reads a structured and a plain report, generates a new one, hits the daily limit', async ({
    page,
  }) => {
    const api = baseApi('manager')
    mockReports(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/ai-reports')

    await expect(page.getByTestId('ai-reader-title')).toContainText('15 ноября')
    await expect(page.getByTestId('ai-block-highlights')).toContainText('Пик загрузки 91%')
    await expect(page.getByTestId('ai-block-problems')).toContainText('девять тревог')
    await expect(page.getByTestId('ai-block-recommendations')).toContainText('официанта на террасу')
    await expect(page.getByTestId('ai-source')).toContainText('Шаблонный')

    await page.getByTestId('ai-report-1').click()
    await expect(page.getByTestId('ai-text')).toContainText('Простой текст отчёта.')
    await expect(page.getByTestId('ai-source')).toContainText('llm-x')

    await page.getByTestId('ai-generate').click()
    await page.getByTestId('ai-gen-date').fill('2026-11-13')
    await page.getByTestId('ai-gen-submit').click()
    await expect
      .poll(() => api.state.generated[0])
      .toEqual({ venue_id: 1, period_type: 'daily', period_start: '2026-11-13' })
    await expect(page.getByTestId('ai-report-3')).toBeVisible()

    // the 6th manual generation of the day is refused
    await page.getByTestId('ai-generate').click()
    await page.getByTestId('ai-gen-submit').click()
    await expect(page.getByTestId('ai-generate-modal')).toContainText('Лимит 5 отчётов')
  })

  test('the starter plan sees the upsell instead of the page', async ({ page }) => {
    const api = baseApi('owner')
    api.on('GET', '/organization', () =>
      ok({
        id: 1,
        name: 'Demo Cafe',
        slug: 'demo-cafe',
        status: 'active',
        plan: {
          id: 1,
          code: 'starter',
          name: 'Starter',
          limits: { ...BUSINESS_LIMITS, ai_reports: false, waiter_kpi: false },
        },
        trial_ends_at: null,
        settings: {},
        usage: { venues: 1, cameras: 1, tables: 2 },
      }),
    )
    await api.attach(page)
    await signIn(page)
    await page.goto('/ai-reports')
    await expect(page.getByTestId('plan-upsell')).toBeVisible()
    await expect(page.getByTestId('ai-reports-view')).toHaveCount(0)
  })

  test('a waiter cannot open the reports (403)', async ({ page }) => {
    const api = baseApi('waiter')
    await api.attach(page)
    await signIn(page)
    await page.goto('/ai-reports')
    await expect(page).toHaveURL(/\/403/)
  })
})

test.describe('T46 audit log', () => {
  test('lists entries and filters by action', async ({ page }) => {
    const api = baseApi('owner')
    mockAdmin(api)
    api.state.auditLogs = [
      {
        id: 2,
        action: 'venue.settings_updated',
        subject_type: 'App\\Models\\Venue',
        subject_id: 1,
        user: { id: 1, name: 'Айдар Омаров' },
        before: { 'thresholds.wait_threshold_sec': 300 },
        after: { 'thresholds.wait_threshold_sec': 120 },
        ip: '10.0.0.1',
        created_at: '2026-11-16T09:00:00Z',
      },
      {
        id: 1,
        action: 'team.role_changed',
        subject_type: 'App\\Models\\Membership',
        subject_id: 4,
        user: { id: 1, name: 'Айдар Омаров' },
        before: { role: 'waiter' },
        after: { role: 'manager' },
        ip: null,
        created_at: '2026-11-15T09:00:00Z',
      },
    ]
    await api.attach(page)
    await signIn(page)
    await page.goto('/audit')

    await expect(page.getByTestId('audit-row-venue.settings_updated')).toContainText(
      'Изменены настройки заведения',
    )
    await page.getByTestId('audit-row-venue.settings_updated').getByRole('button').click()
    await expect(page.getByTestId('audit-details-2')).toContainText('wait_threshold_sec')
    await expect(page.getByTestId('audit-details-2')).toContainText('120')

    await page.getByTestId('audit-action').selectOption('team.role_changed')
    await expect(page.getByTestId('audit-row-venue.settings_updated')).toHaveCount(0)
    await expect(page.getByTestId('audit-row-team.role_changed')).toBeVisible()
    expect(api.state.auditQueries.at(-1)).toMatchObject({ action: 'team.role_changed' })
  })

  test('a manager cannot open the audit log (403)', async ({ page }) => {
    const api = baseApi('manager')
    await api.attach(page)
    await signIn(page)
    await page.goto('/audit')
    await expect(page).toHaveURL(/\/403/)
  })
})
