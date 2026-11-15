import { useIntervalFn } from '@vueuse/core'
import { onBeforeUnmount, onMounted, watch, type Ref } from 'vue'
import { hallApi } from '@/api/venues'
import type { AppNotification } from '@/api/types'
import {
  createTransport,
  type RealtimeChannel,
  type RealtimeState,
  type RealtimeTransport,
} from '@/realtime/echo'
import { useAuthStore } from '@/stores/auth'
import { useHallStore, type SummaryPayload, type TableUpdatedPayload } from '@/stores/hall'

export const POLL_INTERVAL_MS = 10_000

/**
 * Keeps the hall store in sync (05 §4): first load from `GET hall-state`, then Echo events on the
 * `tables` and `alerts` channels. If the socket is down (or not configured) `hall-state` is polled every
 * 10 s and the connection indicator says so; when the socket returns the state is reloaded in full.
 */
export function useVenueRealtime(
  venueId: Ref<number>,
  opts: { alerts?: boolean; onAlert?: (n: AppNotification) => void } = {},
) {
  const hall = useHallStore()
  const auth = useAuthStore()
  let transport: RealtimeTransport | null = null
  let channels: RealtimeChannel[] = []
  let offState: (() => void) | null = null
  let started = false

  async function load(): Promise<void> {
    if (!venueId.value) return
    const id = venueId.value
    hall.loading = !hall.loaded
    try {
      const state = await hallApi.state(id)
      if (id !== venueId.value) return
      hall.applyState(state)
      if (hall.connection === 'offline') hall.connection = 'polling'
    } catch {
      hall.error = true
      hall.connection = 'offline'
    } finally {
      hall.loading = false
    }
  }

  const poll = useIntervalFn(() => void load(), POLL_INTERVAL_MS, { immediate: false })

  function onState(state: RealtimeState): void {
    if (state === 'connected') {
      const wasLive = hall.connection === 'live'
      hall.connection = 'live'
      poll.pause()
      if (!wasLive) void load() // reconnected: take the whole state again
    } else if (state === 'disconnected') {
      hall.connection = 'polling'
      poll.resume()
    }
  }

  function subscribe(): void {
    unsubscribe()
    const org = auth.orgId
    if (!transport || !org) return
    const base = `org.${org}.venue.${venueId.value}`
    const tables = transport.channel(`${base}.tables`)
    tables.on('TableUpdated', ((p: TableUpdatedPayload) => hall.applyTableUpdated(p)) as (
      p: never,
    ) => void)
    tables.on('HallSummaryUpdated', ((p: SummaryPayload) => hall.applySummary(p)) as (
      p: never,
    ) => void)
    channels.push(tables)
    if (opts.alerts) {
      const alerts = transport.channel(`${base}.alerts`)
      alerts.on('AlertRaised', ((p: { notification: AppNotification }) => {
        if (p?.notification && hall.raiseAlert(p.notification)) opts.onAlert?.(p.notification)
      }) as (p: never) => void)
      alerts.on('AlertResolved', ((p: { notification: AppNotification }) => {
        if (p?.notification) hall.resolveAlert(p.notification)
      }) as (p: never) => void)
      // hosts may not join the alerts channel (managers only): the banner then relies on table statuses
      alerts.onError(() => undefined)
      channels.push(alerts)
    }
  }

  function unsubscribe(): void {
    channels.forEach((c) => c.leave())
    channels = []
  }

  function start(): void {
    if (started) return
    started = true
    if (hall.venueId !== venueId.value) hall.reset(venueId.value)
    transport = createTransport()
    hall.realtimeAvailable = transport !== null
    hall.connection = 'polling'
    void load()
    if (transport) {
      offState = transport.onState(onState)
      subscribe()
      onState(transport.state())
      if (transport.state() !== 'connected') poll.resume()
    } else {
      poll.resume()
    }
  }

  function stop(): void {
    started = false
    poll.pause()
    offState?.()
    offState = null
    unsubscribe()
    transport?.disconnect()
    transport = null
  }

  function onVisible(): void {
    if (document.visibilityState === 'visible' && started) void load()
  }

  onMounted(() => {
    start()
    document.addEventListener('visibilitychange', onVisible)
  })
  onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', onVisible)
    stop()
  })

  watch(venueId, () => {
    if (!started) return
    hall.reset(venueId.value)
    subscribe()
    void load()
  })

  return { reload: load }
}
