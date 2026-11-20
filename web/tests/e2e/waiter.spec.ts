import { expect, test, type Page } from '@playwright/test'
import { baseApi, signIn, type MockApi } from './mock-api'
import { emitSocket, fakeRealtime } from './mock-realtime'
import { alertRow, mockWaiter } from './mock-waiter'

/**
 * T44 acceptance (07-build-plan), mobile viewport: an alert arrives on screen, "Принял" answers it through the
 * API; offline actions wait in the queue and go out when the network is back; Web Push subscription is registered.
 */
async function open(page: Page, api: MockApi, path = '/waiter') {
  await fakeRealtime(page)
  await api.attach(page)
  await signIn(page)
  await page.addInitScript(() => localStorage.setItem('hv_push_prompt', '1'))
  await page.goto(path)
}

test.describe('T44 waiter app (mobile)', () => {
  test('four bottom tabs keep the profile inside the waiter app', async ({ page }) => {
    const api = baseApi('waiter')
    mockWaiter(api)
    await open(page, api)

    for (const tab of ['tables', 'notifications', 'shift', 'profile'])
      await expect(page.getByTestId(`waiter-tab-${tab}`)).toBeVisible()
    await page.getByTestId('waiter-tab-profile').click()
    await expect(page).toHaveURL(/\/waiter\/profile$/)
    await expect(page.getByTestId('waiter-tab-profile')).toHaveAttribute('aria-current', 'page')
  })

  test('owner sees four primary sections in the bottom bar', async ({ page }) => {
    const api = baseApi('owner')
    await api.attach(page)
    await signIn(page)
    await page.goto('/dashboard')

    const bar = page.getByTestId('mobile-nav')
    await expect(bar.locator('a')).toHaveCount(4)
    for (const section of ['overview', 'floor', 'events', 'chart'])
      await expect(page.getByTestId(`mobile-nav-${section}`)).toBeVisible()
    await page.getByTestId('mobile-nav-events').click()
    await expect(page).toHaveURL(/\/venues\/1\/events$/)
    await expect(page.getByTestId('mobile-nav-events')).toHaveAttribute('aria-current', 'page')
  })

  for (const role of ['host', 'installer'] as const) {
    test(`${role} sees only available sections in the bottom bar`, async ({ page }) => {
      const api = baseApi(role)
      await api.attach(page)
      await signIn(page)
      await page.goto('/profile')

      const bar = page.getByTestId('mobile-nav')
      await expect(bar.locator('a, button')).toHaveCount(4)
      await expect(page.getByTestId('mobile-nav-floor')).toBeVisible()
      await expect(page.getByTestId('mobile-nav-overview')).toHaveCount(0)
      if (role === 'host') {
        await expect(page.getByTestId('mobile-nav-events')).toBeVisible()
        await expect(page.getByTestId('mobile-nav-bell')).toBeVisible()
        await expect(page.getByTestId('mobile-nav-setup')).toHaveCount(0)
      } else {
        await expect(page.getByTestId('mobile-nav-setup')).toBeVisible()
        await expect(page.getByTestId('mobile-nav-more')).toBeVisible()
        await page.getByTestId('mobile-nav-more').click()
        await expect(page.getByTestId('nav-hall')).toBeVisible()
      }
    })
  }

  test('my tables: only the assigned zone, "Подошёл" calls service-started', async ({ page }) => {
    const api = baseApi('waiter')
    mockWaiter(api, { assignments: true })
    await open(page, api)

    await expect(page.getByTestId('waiter-table-card-T02')).toBeVisible()
    await expect(page.getByTestId('waiter-table-card-T01')).toHaveCount(0) // zone 1 is not mine
    await expect(page.getByTestId('waiter-shift-status')).toHaveAttribute('data-on', 'true')

    await page.getByTestId('waiter-action-T02').click()
    await expect.poll(() => api.state.serviceCalls).toEqual([2])
    await expect(page.getByTestId('waiter-status-T02')).toHaveAttribute('data-status', 'serving')

    // cleaning → "Убрано"
    await page.getByTestId('waiter-action-T03').click()
    await expect.poll(() => api.state.cleanedCalls).toEqual([3])

    // the second tab is read-only and shows every table
    await page.getByTestId('waiter-tab-all').click()
    await expect(page.getByTestId('waiter-table-card-T01')).toBeVisible()
    await expect(page.getByTestId('waiter-action-T01')).toHaveCount(0)
  })

  test('an alert arrives over the socket; "Принял" answers it and clears the badge', async ({
    page,
  }) => {
    const api = baseApi('waiter')
    mockWaiter(api)
    await open(page, api, '/waiter/notifications')
    await expect(page.getByTestId('empty-state')).toBeVisible()

    const n = alertRow()
    api.state.notifications.push(n)
    await emitSocket(page, 'user.1', 'NotificationCreated', { notification: n })
    const card = page.getByTestId('waiter-alert-T02')
    await expect(card).toBeVisible()
    await expect(page.getByTestId('waiter-unread-badge')).toHaveText('1')

    await card.getByTestId('waiter-btn-accept').click()
    await expect.poll(() => api.state.acks).toEqual([{ id: 'n-1', action: 'accepted' }])
    await expect(card).toHaveAttribute('data-state', 'answered')
    await expect(page.getByTestId('waiter-unread-badge')).toHaveCount(0)
  })

  test('"Иду" and swipe-left "Ложно" send the right actions', async ({ page }) => {
    const api = baseApi('waiter')
    mockWaiter(api)
    api.state.notifications.push(
      alertRow(),
      alertRow({
        id: 'n-2',
        table_id: 1,
        data: { alert_id: 'a-2', table_id: 1, table_number: 'T01', deep_link: '/waiter/tables/1' },
      }),
    )
    await open(page, api, '/waiter/notifications')

    await page.getByTestId('waiter-alert-T02').getByTestId('waiter-btn-on-my-way').click()
    await expect.poll(() => api.state.acks).toEqual([{ id: 'n-1', action: 'on_my_way' }])

    const card = page.getByTestId('waiter-alert-T01')
    const box = (await card.boundingBox())!
    const y = box.y + 30
    await page.mouse.move(box.x + box.width - 20, y)
    await page.mouse.down()
    await page.mouse.move(box.x + box.width / 2, y, { steps: 6 })
    await page.mouse.move(box.x + 20, y, { steps: 6 })
    await page.mouse.up()
    await expect.poll(() => api.state.acks.length).toBe(2)
    expect(api.state.acks[1]).toEqual({ id: 'n-2', action: 'false_alarm' })
  })

  test('offline: the action waits in the queue and is sent when the network returns', async ({
    page,
    context,
  }) => {
    const api = baseApi('waiter')
    mockWaiter(api, { assignments: true })
    await open(page, api)
    await expect(page.getByTestId('waiter-table-card-T02')).toBeVisible()

    await context.setOffline(true)
    await expect(page.getByTestId('waiter-offline-banner')).toBeVisible()
    await page.getByTestId('waiter-action-T02').click()
    await expect(page.getByTestId('waiter-pending-T02')).toBeVisible()
    await expect(page.getByTestId('waiter-status-T02')).toHaveAttribute('data-status', 'serving')
    expect(api.state.serviceCalls).toEqual([])

    await context.setOffline(false)
    await expect.poll(() => api.state.serviceCalls, { timeout: 15_000 }).toEqual([2])
    await expect(page.getByTestId('waiter-pending-T02')).toHaveCount(0)
    await expect(page.getByTestId('waiter-offline-banner')).toHaveCount(0)
  })

  test('push prompt: subscribes with the VAPID key and registers the token (platform=web)', async ({
    page,
  }) => {
    const api = baseApi('waiter')
    mockWaiter(api)
    await fakeRealtime(page)
    await api.attach(page)
    await signIn(page)
    await page.addInitScript(() => {
      let permission: NotificationPermission = 'default'
      Object.defineProperty(Notification, 'permission', { get: () => permission })
      Notification.requestPermission = async () => (permission = 'granted')
      const sub = {
        endpoint: 'https://push.example.test/send/abc123',
        toJSON: () => ({
          endpoint: 'https://push.example.test/send/abc123',
          keys: { p256dh: 'P256', auth: 'AUTHKEY' },
        }),
      }
      const registration = {
        pushManager: {
          getSubscription: async () => null,
          subscribe: async (o: { userVisibleOnly: boolean; applicationServerKey: Uint8Array }) => (
            ((window as unknown as { __subOpts: unknown }).__subOpts = {
              v: o.userVisibleOnly,
              len: o.applicationServerKey.length,
            }),
            sub
          ),
        },
      }
      Object.defineProperty(navigator.serviceWorker, 'ready', {
        get: () => Promise.resolve(registration),
      })
    })
    await page.goto('/waiter')
    await expect(page.getByTestId('push-prompt')).toBeVisible()
    await page.getByTestId('push-enable').click()
    await expect.poll(() => api.state.pushTokens.length).toBe(1)
    expect(api.state.pushTokens[0]).toMatchObject({
      platform: 'web',
      token: 'https://push.example.test/send/abc123',
      subscription: {
        endpoint: 'https://push.example.test/send/abc123',
        keys: { p256dh: 'P256', auth: 'AUTHKEY' },
      },
    })
    expect(
      await page.evaluate(() => (window as unknown as { __subOpts: unknown }).__subOpts),
    ).toEqual({ v: true, len: 65 })
  })

  test('shift page: start, KPIs, end; deep link opens the table', async ({ page }) => {
    const api = baseApi('waiter')
    mockWaiter(api)
    await open(page, api, '/waiter/shift')

    await page.getByTestId('waiter-shift-start').click()
    await expect(page.getByTestId('waiter-shift-elapsed')).toBeVisible()
    await expect(page.getByTestId('waiter-kpi-accepted')).toContainText('5')
    await expect(page.getByTestId('waiter-shift-status')).toHaveAttribute('data-on', 'true')

    await page.getByTestId('waiter-shift-end').click()
    await page.getByTestId('confirm-ok').click()
    await expect(page.getByTestId('waiter-shift-start')).toBeVisible()

    await page.goto('/waiter/tables/2')
    await expect(page.getByTestId('waiter-table-hero')).toContainText('T02')
    await page.getByTestId('waiter-table-action').click()
    await expect.poll(() => api.state.serviceCalls).toEqual([2])
  })

  test('a waiter cannot open /analytics (403)', async ({ page }) => {
    const api = baseApi('waiter')
    mockWaiter(api)
    await open(page, api, '/venues/1/analytics/occupancy')
    await expect(page).toHaveURL(/\/403/)
  })
})
