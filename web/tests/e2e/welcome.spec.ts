import { expect, test } from '@playwright/test'
import { baseApi, signIn } from './mock-api'

/**
 * The public welcome page: a guest on the bare root lands on it, it explains the product, switches language,
 * and leads to registration; a signed-in user still lands in the app from the root.
 */
test.describe('welcome page', () => {
  test('a guest on the root sees the welcome page, not the login form', async ({ page }) => {
    await baseApi('owner').attach(page)
    await page.goto('/')
    await expect(page).toHaveURL(/\/welcome$/)
    await expect(page.getByTestId('welcome')).toBeVisible()
    await expect(page.getByRole('heading', { level: 1 })).toContainText('официанта')
    await expect(page.getByTestId('welcome-demo')).toBeVisible()
  })

  test('the language switch changes the page text', async ({ page }) => {
    await baseApi('owner').attach(page)
    await page.goto('/welcome')
    await page.getByRole('radio', { name: 'EN' }).click()
    await expect(page.getByRole('heading', { level: 1 })).toContainText('waiter')
    await page.getByRole('radio', { name: 'TG' }).click()
    await expect(page.getByRole('heading', { level: 1 })).toContainText('пешхизмат')
  })

  test('the calls to action lead to registration and to the login form', async ({ page }) => {
    await baseApi('owner').attach(page)
    await page.goto('/welcome')
    await page.getByTestId('welcome-hero-register').click()
    await expect(page).toHaveURL(/\/register$/)
    await page.goto('/welcome')
    await page.getByTestId('welcome-login').click()
    await expect(page).toHaveURL(/\/login$/)
  })

  test('a signed-in user opening the root still lands in the app', async ({ page }) => {
    await baseApi('owner').attach(page)
    await signIn(page)
    await page.goto('/')
    await expect(page).not.toHaveURL(/\/welcome/)
    await page.goto('/welcome')
    await expect(page.getByTestId('welcome-open-app')).toBeVisible()
  })

  test('on a phone the page has no horizontal scroll', async ({ page }) => {
    await baseApi('owner').attach(page)
    await page.setViewportSize({ width: 375, height: 800 })
    await page.goto('/welcome')
    await expect(page.getByTestId('welcome-demo')).toBeVisible()
    const overflow = await page.evaluate(
      () => document.documentElement.scrollWidth - document.documentElement.clientWidth,
    )
    expect(overflow).toBeLessThanOrEqual(0)
  })

  test('scrolling changes the phone screen and reverses when scrolling back', async ({ page }) => {
    await baseApi('owner').attach(page)
    await page.goto('/welcome')
    const phone = page.locator('.phone-scene')
    await expect(phone).toHaveAttribute('data-screen', 'hall')
    const phoneBounds = async () => (await page.locator('.phone-body').boundingBox())!
    const hall = await phoneBounds()

    await page
      .locator('.story-panel')
      .first()
      .evaluate((el) => el.scrollIntoView({ block: 'center' }))
    await expect(phone).toHaveAttribute('data-screen', 'events')
    const eventsText = (await page.locator('.story-panel').first().boundingBox())!
    await expect
      .poll(async () => {
        const bounds = await phoneBounds()
        return bounds.x + bounds.width
      })
      .toBeLessThan(eventsText.x)
    const events = await phoneBounds()
    expect(events.x + events.width).toBeLessThan(eventsText.x)
    expect(events.x).toBeLessThan(hall.x - 200)

    await page
      .locator('.story-panel')
      .nth(1)
      .evaluate((el) => el.scrollIntoView({ block: 'center' }))
    await expect(phone).toHaveAttribute('data-screen', 'reports')
    const reportsText = (await page.locator('.story-panel').nth(1).boundingBox())!
    await expect
      .poll(async () => (await phoneBounds()).x)
      .toBeGreaterThan(reportsText.x + reportsText.width)
    const reports = await phoneBounds()
    expect(reportsText.x + reportsText.width).toBeLessThan(reports.x)
    expect(reports.x).toBeGreaterThan(events.x + 200)

    await page
      .locator('.story-panel')
      .last()
      .evaluate((el) => el.scrollIntoView({ block: 'center' }))
    await expect(phone).toHaveAttribute('data-screen', 'waiter')
    const waiterText = (await page.locator('.story-panel').last().boundingBox())!
    await expect
      .poll(async () => {
        const bounds = await phoneBounds()
        return bounds.x + bounds.width
      })
      .toBeLessThan(waiterText.x)
    const waiter = await phoneBounds()
    expect(waiter.x + waiter.width).toBeLessThan(waiterText.x)
    expect(waiter.x).toBeLessThan(reports.x - 200)

    await page.locator('.welcome-statuses').evaluate((el) => el.scrollIntoView({ block: 'start' }))
    await expect(page.locator('.phone-sticky')).toHaveCSS('opacity', '0')

    await page.evaluate(() => window.scrollTo(0, 0))
    await expect(phone).toHaveAttribute('data-screen', 'hall')
  })
})
