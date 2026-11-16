import { expect, test } from '@playwright/test'

/**
 * T44 acceptance "PWA installable" (07-build-plan). Lighthouse 12+ dropped its PWA category, so the installability
 * criteria Chrome itself applies are asserted directly against the production build (`vite preview`, see the `pwa`
 * project in playwright.config.ts): manifest fields, 192/512 icons reachable as real PNGs, a registered and
 * activated service worker that controls the page, and an offline fallback page in the precache.
 */
test.describe('T44 PWA installability (production build)', () => {
  test('manifest declares the installable fields and its icons resolve', async ({
    page,
    request,
  }) => {
    await page.goto('/')
    const href = await page.locator('link[rel="manifest"]').getAttribute('href')
    expect(href).toBeTruthy()

    const res = await request.get(new URL(href!, page.url()).toString())
    expect(res.ok()).toBe(true)
    const manifest = await res.json()
    expect(manifest.name).toBeTruthy()
    expect(manifest.short_name).toBeTruthy()
    expect(manifest.start_url).toBe('/')
    expect(['standalone', 'fullscreen', 'minimal-ui']).toContain(manifest.display)
    expect(manifest.theme_color).toMatch(/^#/)
    expect(manifest.background_color).toMatch(/^#/)

    const sizes = new Set<string>(manifest.icons.map((i: { sizes: string }) => i.sizes))
    expect(sizes.has('192x192')).toBe(true)
    expect(sizes.has('512x512')).toBe(true)
    expect(manifest.icons.some((i: { purpose?: string }) => i.purpose === 'maskable')).toBe(true)
    for (const icon of manifest.icons as { src: string; type: string }[]) {
      const r = await request.get(new URL(icon.src, page.url()).toString())
      expect(r.ok(), icon.src).toBe(true)
      expect(r.headers()['content-type']).toContain(icon.type)
      const body = await r.body()
      expect(body.subarray(1, 4).toString()).toBe('PNG')
    }
  })

  test('the service worker registers and activates', async ({ page }) => {
    await page.goto('/')
    const scope = await page.evaluate(async () => {
      const reg = await navigator.serviceWorker.ready
      return new URL(reg.scope).pathname
    })
    expect(scope).toBe('/')
    await expect
      .poll(() =>
        page.evaluate(async () => (await navigator.serviceWorker.getRegistration())?.active?.state),
      )
      .toBe('activated')

    // the worker serves the offline fallback from its precache
    const offline = await page.evaluate(async () => {
      const hit = await caches.match('/offline.html')
      return hit ? hit.status : null
    })
    expect(offline).toBe(200)
    await expect(page.locator('meta[name="theme-color"]')).toHaveCount(1)
  })
})
