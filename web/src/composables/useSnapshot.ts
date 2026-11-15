import { onBeforeUnmount, ref } from 'vue'
import { toApiError } from '@/api/errors'
import { camerasApi } from '@/api/venues'

export type SnapshotState = 'idle' | 'waiting' | 'ready' | 'timeout' | 'error'

/**
 * Camera snapshot flow (03 §5): `POST snapshot` asks the agent for a frame, then `GET snapshot`
 * is polled until a newer `taken_at` shows up (05 §3.6: up to 20 s).
 */
export function useSnapshot(
  cameraId: () => number | null,
  opts: { timeoutMs?: number; intervalMs?: number } = {},
) {
  const timeoutMs = opts.timeoutMs ?? 20_000
  const intervalMs = opts.intervalMs ?? 1_500
  const url = ref<string | null>(null)
  const takenAt = ref<string | null>(null)
  const state = ref<SnapshotState>('idle')
  let cancelled = false

  onBeforeUnmount(() => (cancelled = true))

  async function fetchExisting(): Promise<{ url: string; taken_at: string | null } | null> {
    const id = cameraId()
    if (!id) return null
    try {
      return await camerasApi.snapshot(id)
    } catch (e) {
      if (toApiError(e).status === 404) return null
      throw e
    }
  }

  /** Shows the last stored snapshot, if any. */
  async function loadExisting(): Promise<void> {
    try {
      const s = await fetchExisting()
      if (s) {
        url.value = s.url
        takenAt.value = s.taken_at
        state.value = 'ready'
      }
    } catch {
      state.value = 'error'
    }
  }

  /** Asks the agent for a fresh frame and waits for it. */
  async function request(): Promise<void> {
    const id = cameraId()
    if (!id) return
    state.value = 'waiting'
    const before = takenAt.value
    try {
      await camerasApi.requestSnapshot(id)
      const deadline = Date.now() + timeoutMs
      while (!cancelled && Date.now() < deadline) {
        await new Promise((r) => setTimeout(r, intervalMs))
        if (cancelled) return
        const s = await fetchExisting()
        if (s && s.taken_at !== before) {
          url.value = s.url
          takenAt.value = s.taken_at
          state.value = 'ready'
          return
        }
      }
      if (!cancelled) state.value = 'timeout'
    } catch {
      if (!cancelled) state.value = 'error'
    }
  }

  return { url, takenAt, state, loadExisting, request }
}
