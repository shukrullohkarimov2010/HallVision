/** Tiny typed event bus: lets the HTTP layer talk to the UI without importing stores (no cycles). */
import type { ApiError } from '@/api/errors'

export interface BusEvents {
  unauthenticated: void
  'plan-limit': ApiError
  forbidden: ApiError
  'rate-limited': ApiError
  'server-error': { error: ApiError; retry?: () => Promise<unknown> }
}

type Handler<T> = (payload: T) => void
const handlers = new Map<keyof BusEvents, Set<Handler<never>>>()

export function on<K extends keyof BusEvents>(event: K, fn: Handler<BusEvents[K]>): () => void {
  let set = handlers.get(event)
  if (!set) handlers.set(event, (set = new Set()))
  set.add(fn as Handler<never>)
  return () => set.delete(fn as Handler<never>)
}

export function emit<K extends keyof BusEvents>(event: K, payload: BusEvents[K]): void {
  handlers.get(event)?.forEach((fn) => (fn as Handler<BusEvents[K]>)(payload))
}
