import { expect, test } from '@playwright/test'
import { authPayload, baseApi, fail, ok, signIn } from './mock-api'

test.describe('T38 auth, language, role guards', () => {
  test('register → create venue → sign out → sign in', async ({ page }) => {
    const api = baseApi('owner')
    api.on('POST', '/venues', ({ body }) => {
      const venue = {
        ...api.state.venues[0],
        id: 7,
        name: body.name,
        timezone: body.timezone,
      }
      api.state.venues = [venue]
      return { status: 201, body: { data: venue } }
    })
    await api.attach(page)

    await page.goto('/register')
    await page.getByTestId('register-name').fill('Айдар Омаров')
    await page.getByTestId('register-email').fill('aidar@example.kz')
    await page.getByTestId('register-password').fill('SuperSecret123')
    await page.getByTestId('register-org').fill('Chaikhana Group')
    await page.getByTestId('register-submit').click()

    // → "create the first venue"
    await expect(page).toHaveURL(/\/venues\/new\?first=1/)
    expect(api.state.registered).toMatchObject({
      organization_name: 'Chaikhana Group',
      country: 'KZ',
      timezone: expect.any(String),
    })
    await page.getByTestId('venue-name').fill('Chaikhana Abaya')
    await page.getByTestId('venue-submit').click()
    await expect(page).toHaveURL(/\/venues\/7\/setup/)

    // sign out
    await page.getByTestId('user-menu').click()
    await page.getByTestId('logout').click()
    await expect(page).toHaveURL(/\/login/)
    expect(await page.evaluate(() => localStorage.getItem('hv_token'))).toBeNull()

    // sign in again
    await page.getByTestId('login-email').fill('aidar@example.kz')
    await page.getByTestId('login-password').fill('SuperSecret123')
    await page.getByTestId('login-submit').click()
    await expect(page.getByTestId('layout-dashboard')).toBeVisible()
  })

  test('wrong password shows an error and stays on /login', async ({ page }) => {
    const api = baseApi('owner')
    await api.attach(page)
    await page.goto('/login')
    await page.getByTestId('login-email').fill('a@b.kz')
    await page.getByTestId('login-password').fill('wrong-password')
    await page.getByTestId('login-submit').click()
    await expect(page.getByTestId('login-error')).toBeVisible()
    await expect(page).toHaveURL(/\/login/)
  })

  test('two-factor step asks for the code', async ({ page }) => {
    const api = baseApi('owner')
    api.on('POST', '/auth/login', () => ok({ requires_two_factor: true, challenge_id: 'ch-1' }))
    api.on('POST', '/auth/two-factor/verify', ({ body }) =>
      body.code === '123456'
        ? ok(authPayload('owner'))
        : fail(422, 'validation_failed', { code: ['bad'] }),
    )
    await api.attach(page)
    await page.goto('/login')
    await page.getByTestId('login-email').fill('a@b.kz')
    await page.getByTestId('login-password').fill('whatever12345')
    await page.getByTestId('login-submit').click()
    await expect(page.getByTestId('two-factor')).toBeVisible()
    await page.getByTestId('login-2fa-code').fill('123456')
    await expect(page.getByTestId('layout-dashboard')).toBeVisible()
  })

  test('language switch ru → tg → en changes the UI and leaves no raw keys', async ({ page }) => {
    await baseApi('owner').attach(page)
    await page.goto('/login')
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(/Войдите/)
    await page.getByTestId('locale-tg').click()
    await expect(page.getByRole('heading', { level: 1 })).not.toHaveText(/Войдите/)
    await expect(page.locator('html')).toHaveAttribute('lang', 'tg')
    await page.getByTestId('locale-en').click()
    await expect(page.getByRole('heading', { level: 1 })).toHaveText(/Sign in/i)
    const text = await page.locator('body').innerText()
    expect(text).not.toMatch(/\b(auth|common|nav|hall)\.[a-z]+/)
    await page.reload()
    await expect(page.locator('html')).toHaveAttribute('lang', 'en')
  })

  test('guests are redirected to /login with ?redirect=', async ({ page }) => {
    await baseApi('owner').attach(page)
    await page.goto('/venues/1/analytics/occupancy')
    await expect(page).toHaveURL(/\/login\?redirect=(%2F|\/)venues(%2F|\/)1/)
  })

  test('E11: a waiter opening /analytics gets the 403 page', async ({ page }) => {
    const api = baseApi('waiter')
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/analytics/occupancy')
    await expect(page.getByTestId('forbidden')).toBeVisible()
    // the waiter lands in the waiter app from the root
    await page.goto('/')
    await expect(page).toHaveURL(/\/waiter/)
  })

  test('owner with several organizations picks one', async ({ page }) => {
    const api = baseApi('owner')
    api.on('GET', '/auth/me', () => {
      const p = authPayload('owner')
      return ok({
        ...p,
        user: {
          ...p.user,
          memberships: [
            { organization_id: 1, venue_id: null, role: 'owner' },
            { organization_id: 2, venue_id: null, role: 'owner' },
          ],
        },
        organizations: [
          { id: 1, name: 'Demo Cafe', plan: 'pro', status: 'active' },
          { id: 2, name: 'Second Place', plan: 'starter', status: 'trial' },
        ],
      })
    })
    await api.attach(page)
    await page.addInitScript(() => localStorage.setItem('hv_token', 'tok'))
    await page.goto('/dashboard')
    await expect(page).toHaveURL(/\/select-org/)
    await page.getByTestId('org-2').click()
    await expect(page.getByTestId('layout-dashboard')).toBeVisible()
  })
})
