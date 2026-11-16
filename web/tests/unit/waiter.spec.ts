import { describe, expect, it, vi } from 'vitest'
import type { AppNotification, Table } from '@/api/types'
import { ActionQueue, isRetryable, type QueueItem, type QueuedAction } from '@/lib/actionQueue'
import { memoryStore } from '@/lib/idb'
import { deviceName, toTokenPayload, urlBase64ToUint8Array } from '@/lib/push'
import { groupAlerts } from '@/stores/notifications'
import { assignedTables } from '@/stores/waiter'

function queue(run: (a: QueuedAction) => Promise<unknown>) {
  let clock = 1000
  const storage = memoryStore<QueueItem>()
  return { q: new ActionQueue(storage, run, () => clock++), storage }
}

describe('offline action queue', () => {
  it('replays in order and empties the queue', async () => {
    const seen: string[] = []
    const { q } = queue(
      async (a) => void seen.push(a.kind + ':' + ('tableId' in a ? a.tableId : a.notificationId)),
    )
    await q.enqueue({ kind: 'service_started', tableId: 1 })
    await q.enqueue({ kind: 'ack', notificationId: 'n1', action: 'accepted' })
    await q.enqueue({ kind: 'cleaned', tableId: 2 })
    expect(await q.flush()).toEqual({ sent: 3, dropped: 0, kept: 0 })
    expect(seen).toEqual(['service_started:1', 'ack:n1', 'cleaned:2'])
    expect(await q.list()).toEqual([])
  })

  it('does not queue the same action twice', async () => {
    const { q } = queue(async () => undefined)
    await q.enqueue({ kind: 'cleaned', tableId: 4 })
    await q.enqueue({ kind: 'cleaned', tableId: 4 })
    await q.enqueue({ kind: 'service_started', tableId: 4 })
    expect(await q.list()).toHaveLength(2)
  })

  it('stops at a network failure and keeps the rest in order', async () => {
    const run = vi
      .fn<(a: QueuedAction) => Promise<unknown>>()
      .mockResolvedValueOnce(undefined)
      .mockRejectedValueOnce({ status: 0 })
    const { q } = queue(run)
    await q.enqueue({ kind: 'service_started', tableId: 1 })
    await q.enqueue({ kind: 'service_started', tableId: 2 })
    await q.enqueue({ kind: 'cleaned', tableId: 3 })
    expect(await q.flush()).toEqual({ sent: 1, dropped: 0, kept: 2 })
    expect(run).toHaveBeenCalledTimes(2)
    const left = await q.list()
    expect(left.map((i) => i.action)).toEqual([
      { kind: 'service_started', tableId: 2 },
      { kind: 'cleaned', tableId: 3 },
    ])
    expect(left[0].attempts).toBe(1)
  })

  it('drops items the server definitively refuses (409 already done)', async () => {
    const run = vi
      .fn<(a: QueuedAction) => Promise<unknown>>()
      .mockRejectedValueOnce({ status: 409 })
      .mockResolvedValueOnce(undefined)
    const { q } = queue(run)
    await q.enqueue({ kind: 'service_started', tableId: 1 })
    await q.enqueue({ kind: 'cleaned', tableId: 2 })
    expect(await q.flush()).toEqual({ sent: 1, dropped: 1, kept: 0 })
    expect(await q.list()).toEqual([])
  })

  it('classifies retryable statuses', () => {
    expect([0, 429, 500, 503].every(isRetryable)).toBe(true)
    expect([401, 404, 409, 422].some(isRetryable)).toBe(false)
  })
})

const row = (id: string, over: Partial<AppNotification> = {}): AppNotification => ({
  id,
  type: 'wait_exceeded',
  title: 't',
  body: 'b',
  table_id: 1,
  data: { alert_id: 'a1' },
  status: 'sent',
  sent_at: '2026-11-16T10:00:00Z',
  acknowledged_at: null,
  ack_action: null,
  repeat_no: 0,
  ...over,
})

describe('alert grouping', () => {
  it('collapses repeats of one alert into the newest row', () => {
    const items = groupAlerts([
      row('n3', { repeat_no: 2, sent_at: '2026-11-16T10:06:00Z' }),
      row('n2', { repeat_no: 1, sent_at: '2026-11-16T10:03:00Z' }),
      row('n1'),
      row('x1', { data: { alert_id: 'a2' }, sent_at: '2026-11-16T09:00:00Z' }),
    ])
    expect(items.map((i) => i.latest.id)).toEqual(['n3', 'x1'])
  })

  it('treats the alert as answered when any repeat was acknowledged', () => {
    const [item] = groupAlerts([
      row('n2', { repeat_no: 1, sent_at: '2026-11-16T10:03:00Z' }),
      row('n1', { acknowledged_at: '2026-11-16T10:01:00Z', ack_action: 'on_my_way' }),
    ])
    expect(item.answered?.ack_action).toBe('on_my_way')
  })

  it('marks resolved alerts', () => {
    const [item] = groupAlerts([
      row('n1', { data: { alert_id: 'a1', resolved_at: '2026-11-16T10:05:00Z' } }),
    ])
    expect(item.resolved).toBe(true)
  })
})

describe('assigned tables', () => {
  const t = (id: number, zone: number | null): Table =>
    ({ id, zone_id: zone, number: `T${id}` }) as Table
  const tables = [t(1, 10), t(2, 10), t(3, 11), t(4, null)]
  it('returns null (no filter) without assignments', () => {
    expect(assignedTables(tables, [])).toBeNull()
  })
  it('combines zones and single tables', () => {
    const got = assignedTables(tables, [
      { zone_id: 10, table_id: null },
      { zone_id: null, table_id: 4 },
    ])
    expect(got?.map((x) => x.id)).toEqual([1, 2, 4])
  })
})

describe('web push helpers', () => {
  it('builds the push-token body of 03 §5 for the browser', () => {
    const body = toTokenPayload(
      { endpoint: 'https://push.example/abc', keys: { p256dh: 'P', auth: 'A' } },
      'Chrome / Android',
    )
    expect(body).toEqual({
      platform: 'web',
      token: 'https://push.example/abc',
      subscription: { endpoint: 'https://push.example/abc', keys: { p256dh: 'P', auth: 'A' } },
      device_name: 'Chrome / Android',
    })
  })
  it('decodes a URL-safe VAPID key', () => {
    const bytes = urlBase64ToUint8Array('SGVsbG8_')
    expect(Array.from(bytes)).toEqual([72, 101, 108, 108, 111, 63])
  })
  it('names the device', () => {
    expect(deviceName('Mozilla/5.0 (Linux; Android 14) Chrome/120.0 Mobile Safari/537.36')).toBe(
      'Chrome / Android',
    )
  })
})
