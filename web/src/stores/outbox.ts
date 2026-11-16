import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { toApiError } from '@/api/errors'
import type { Table, TableStatus } from '@/api/types'
import { tablesApi } from '@/api/venues'
import { notificationsApi } from '@/api/waiter'
import { createActionQueue, type QueueItem, type QueuedAction } from '@/lib/actionQueue'
import { useHallStore } from './hall'

export type PerformResult = 'sent' | 'queued'

/** Executes one queued action against the API (also used for the live attempt). */
export async function runAction(a: QueuedAction): Promise<unknown> {
  try {
    switch (a.kind) {
      case 'service_started':
        return await tablesApi.serviceStarted(a.tableId)
      case 'cleaned':
        return await tablesApi.cleaned(a.tableId)
      case 'ack':
        return await notificationsApi.ack(a.notificationId, a.action)
    }
  } catch (e) {
    // the HTTP layer already rejects with an ApiError; keep `status` readable for the queue
    throw toApiError(e)
  }
}

/**
 * Offline action queue of the waiter app (05 §3.9): actions done without a connection wait in IndexedDB
 * ("Ожидает отправки") and are sent in order when the network is back.
 */
export const useOutboxStore = defineStore('outbox', () => {
  const pending = ref<QueueItem[]>([])
  const online = ref(typeof navigator === 'undefined' ? true : navigator.onLine)
  const flushing = ref(false)
  /** Bumped after every flush that sent something, so views reload their data. */
  const flushedTick = ref(0)
  const queue = createActionQueue(runAction)
  let started = false
  let timer: ReturnType<typeof setInterval> | null = null

  const count = computed(() => pending.value.length)

  async function refresh(): Promise<void> {
    pending.value = await queue.list()
  }

  /** Status a table is shown with while its action is still waiting in the queue. */
  function overlayStatus(tableId: number): TableStatus | null {
    for (const i of pending.value) {
      if (i.action.kind === 'service_started' && i.action.tableId === tableId) return 'serving'
      if (i.action.kind === 'cleaned' && i.action.tableId === tableId) return 'free'
    }
    return null
  }
  function hasPendingAck(notificationId: string): boolean {
    return pending.value.some(
      (i) => i.action.kind === 'ack' && i.action.notificationId === notificationId,
    )
  }
  function hasPendingTable(tableId: number): boolean {
    return pending.value.some(
      (i) => i.action.kind !== 'ack' && (i.action as { tableId: number }).tableId === tableId,
    )
  }

  /** Runs the action now, or queues it when there is no network. Definite API errors propagate to the caller. */
  async function perform(action: QueuedAction): Promise<PerformResult> {
    if (!online.value) {
      await queue.enqueue(action)
      await refresh()
      return 'queued'
    }
    try {
      const res = await runAction(action)
      // table actions answer with the updated table: show it right away, the socket confirms later
      if (res && typeof res === 'object' && 'layout' in res && 'status' in res)
        useHallStore().applyTableUpdated({ table: res as Table, event: null })
      return 'sent'
    } catch (e) {
      const err = toApiError(e)
      if (err.status === 0) {
        online.value = false
        await queue.enqueue(action)
        await refresh()
        return 'queued'
      }
      throw err
    }
  }

  async function flush(): Promise<void> {
    if (flushing.value || !pending.value.length) return
    flushing.value = true
    try {
      const res = await queue.flush()
      await refresh()
      if (res.sent || res.dropped) flushedTick.value++
      if (res.kept === 0) online.value = true
    } finally {
      flushing.value = false
    }
  }

  function onOnline(): void {
    online.value = true
    void flush()
  }
  function onOffline(): void {
    online.value = false
  }
  function onVisible(): void {
    if (document.visibilityState === 'visible') void flush()
  }

  async function start(): Promise<void> {
    if (started) return
    started = true
    window.addEventListener('online', onOnline)
    window.addEventListener('offline', onOffline)
    document.addEventListener('visibilitychange', onVisible)
    // a stuck queue (server hiccup) is retried every 15 s
    timer = setInterval(() => void flush(), 15_000)
    await refresh()
    void flush()
  }

  function stop(): void {
    if (!started) return
    started = false
    window.removeEventListener('online', onOnline)
    window.removeEventListener('offline', onOffline)
    document.removeEventListener('visibilitychange', onVisible)
    if (timer) clearInterval(timer)
    timer = null
  }

  return {
    pending,
    online,
    flushing,
    flushedTick,
    count,
    refresh,
    overlayStatus,
    hasPendingAck,
    hasPendingTable,
    perform,
    flush,
    start,
    stop,
  }
})
