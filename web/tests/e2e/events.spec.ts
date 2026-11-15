import { expect, test } from '@playwright/test'
import { baseApi, ok, paged, signIn, type MockApi } from './mock-api'
import { makeTable } from './mock-venue'

/** 130 events, newest first; every 5th (starting at 0) has a ready clip. */
function makeEvents(n = 130) {
  return Array.from({ length: n }, (_, i) => ({
    id: n - i,
    uuid: `u-${n - i}`,
    type: i % 5 === 0 ? 'table.wait_exceeded' : 'table.seated',
    table_id: 1 + (i % 2),
    table_number: `T0${1 + (i % 2)}`,
    session_id: 1,
    from_status: i % 5 === 0 ? 'seated' : 'free',
    to_status: i % 5 === 0 ? 'waiting' : 'seated',
    confidence: 0.9,
    source: 'ai',
    user: null,
    occurred_at: new Date(Date.UTC(2026, 10, 15, 14, 0) - i * 60_000).toISOString(),
    clip: i % 5 === 0 ? { id: 900 + i, status: 'ready' } : null,
    payload: {},
  }))
}

function mockEvents(api: MockApi, all = makeEvents()) {
  api.state.tables = [makeTable(1, 1), makeTable(2, 1, { number: 'T02' })]
  api.state.clipDeleted = []
  api.on('GET', '/venues/1/tables', () => paged(api.state.tables))
  api.on('GET', '/venues/1/events', ({ query }) => {
    const types = query.getAll('type[]')
    let rows = all
    if (types.length) rows = rows.filter((e) => types.includes(e.type))
    if (query.get('with_clip')) rows = rows.filter((e) => e.clip)
    const per = Number(query.get('per_page') ?? 25)
    const page = Number(query.get('page') ?? 1)
    return ok(rows.slice((page - 1) * per, page * per), {
      page,
      per_page: per,
      total: rows.length,
      last_page: Math.max(1, Math.ceil(rows.length / per)),
    })
  })
  api.on('GET', '/clips/{id}', ({ params }) => {
    api.state.clipViews = [...(api.state.clipViews ?? []), Number(params.id)]
    return ok({ url: 'data:video/mp4;base64,', expires_in: 300 })
  })
  api.on('DELETE', '/clips/{id}', ({ params }) => {
    api.state.clipDeleted.push(Number(params.id))
    return { status: 204 }
  })
}

test.describe('T42 events and clips', () => {
  test('feed renders in the venue time zone, loads more, filters by type', async ({ page }) => {
    const api = baseApi('owner')
    mockEvents(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/events')

    await expect(page.getByTestId('events-row').first()).toBeVisible()
    await expect(page.getByTestId('events-list')).toContainText('130')
    // 14:00 UTC is 19:00 in Asia/Almaty
    await expect(page.getByTestId('events-row').first()).toContainText('19:00')
    // the list is windowed: far fewer DOM rows than events
    expect(await page.getByTestId('events-row').count()).toBeLessThan(40)

    // second page appears on request
    await page.getByTestId('events-more').click()
    await expect(page.getByTestId('events-list')).toContainText(/100/)

    // type filter sends type[]
    await page.getByTestId('events-filter-types').locator('summary').click()
    await page.getByTestId('events-type-table.wait_exceeded').check()
    await expect(page.getByTestId('events-list')).toContainText(
      /Показано 26 из 26|Showing 26 of 26/,
    )
    expect(
      api.calls.some(
        (c) =>
          c.path.endsWith('/events') && c.query.getAll('type[]').includes('table.wait_exceeded'),
      ),
    ).toBe(true)
    await expect(page.getByTestId('events-row').first()).toHaveAttribute(
      'data-event-type',
      'table.wait_exceeded',
    )
  })

  test('E10: opening a clip plays it, tells the viewer it is logged, delete works', async ({
    page,
  }) => {
    const api = baseApi('owner')
    mockEvents(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/events')

    await page.getByTestId('events-row').first().click()
    await expect(page.getByTestId('clip-modal')).toBeVisible()
    await expect(page.getByTestId('clip-video')).toHaveAttribute('src', /^data:video/)
    await expect(page.getByTestId('clip-log-notice')).toBeVisible()
    // GET /clips/{id} is what writes clip_access_logs on the server
    expect(api.state.clipViews).toEqual([900])

    // false detection → feedback
    api.on('POST', '/tables/{id}/feedback', () => ({ status: 204 }))
    await page.getByTestId('clip-false-positive').click()
    await expect(page.getByTestId('toast').first()).toBeVisible()
    expect(api.callsTo('POST', /\/tables\/\d+\/feedback$/)[0].body.kind).toBe('wrong_status')

    await page.getByTestId('clip-delete').click()
    await page.getByTestId('confirm-ok').click()
    await expect(page.getByTestId('clip-modal')).toBeHidden()
    expect(api.state.clipDeleted).toEqual([900])
  })

  test('a host sees the feed but no clips', async ({ page }) => {
    const api = baseApi('host')
    mockEvents(api)
    await api.attach(page)
    await signIn(page)
    await page.goto('/venues/1/events')
    await expect(page.getByTestId('events-row').first()).toBeVisible()
    await expect(page.getByTestId('events-with-clip')).toHaveCount(0)
    await page.getByTestId('events-row').first().click()
    await expect(page.getByTestId('clip-modal')).toHaveCount(0)
  })
})
