import type { AckAction } from '@/api/types'
import { idbStore, memoryStore, type KeyValueStore } from './idb'

/** Waiter actions that may be performed offline and replayed later (05 §3.9). */
export type QueuedAction =
  | { kind: 'service_started'; tableId: number }
  | { kind: 'cleaned'; tableId: number }
  | { kind: 'ack'; notificationId: string; action: AckAction }

export interface QueueItem {
  id: string
  action: QueuedAction
  createdAt: number
  attempts: number
}

export interface FlushResult {
  sent: number
  dropped: number
  kept: number
}

/** Failure classes of a replay: a network problem or server fault keeps the item, a definite answer drops it. */
export function isRetryable(status: number): boolean {
  return status === 0 || status === 429 || status >= 500
}

const sameTarget = (a: QueuedAction, b: QueuedAction): boolean => {
  if (a.kind !== b.kind) return false
  if (a.kind === 'ack') return a.notificationId === (b as typeof a).notificationId
  return a.tableId === (b as typeof a).tableId
}

/**
 * FIFO queue persisted in IndexedDB. `run` performs one action against the API and throws an object with a
 * numeric `status` on failure. Items are replayed in order; flushing stops at the first retryable failure so the
 * order of actions is preserved. 4xx answers (409 already done, 404 gone, 422 no longer valid) drop the item.
 */
export class ActionQueue {
  private flushing: Promise<FlushResult> | null = null

  constructor(
    private readonly storage: KeyValueStore<QueueItem>,
    private readonly run: (a: QueuedAction) => Promise<unknown>,
    private readonly now: () => number = Date.now,
  ) {}

  async list(): Promise<QueueItem[]> {
    return (await this.storage.all()).sort((a, b) => a.createdAt - b.createdAt)
  }

  /** Adds an action unless an identical one is already waiting. */
  async enqueue(action: QueuedAction): Promise<QueueItem> {
    const existing = (await this.list()).find((i) => sameTarget(i.action, action))
    if (existing) return existing
    const item: QueueItem = {
      id: `${this.now()}-${Math.random().toString(36).slice(2, 8)}`,
      action,
      createdAt: this.now(),
      attempts: 0,
    }
    await this.storage.put(item.id, item)
    return item
  }

  flush(): Promise<FlushResult> {
    if (!this.flushing) {
      this.flushing = this.doFlush().finally(() => (this.flushing = null))
    }
    return this.flushing
  }

  private async doFlush(): Promise<FlushResult> {
    const result: FlushResult = { sent: 0, dropped: 0, kept: 0 }
    const items = await this.list()
    for (let i = 0; i < items.length; i++) {
      const item = items[i]
      try {
        await this.run(item.action)
        await this.storage.delete(item.id)
        result.sent++
      } catch (e) {
        const status = Number((e as { status?: number })?.status ?? 0)
        if (isRetryable(status)) {
          await this.storage.put(item.id, { ...item, attempts: item.attempts + 1 })
          result.kept = items.length - i
          return result
        }
        await this.storage.delete(item.id)
        result.dropped++
      }
    }
    return result
  }
}

export function createActionQueue(
  run: (a: QueuedAction) => Promise<unknown>,
  storage?: KeyValueStore<QueueItem>,
): ActionQueue {
  const store =
    storage ??
    (typeof indexedDB !== 'undefined'
      ? idbStore<QueueItem>('hv-waiter', 'queue')
      : memoryStore<QueueItem>())
  return new ActionQueue(store, run)
}
