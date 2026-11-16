import Echo from 'laravel-echo'
import Pusher from 'pusher-js'
import { TOKEN_KEY } from '@/api/http'

/**
 * Realtime transport (05 §4): Laravel Echo over Reverb (Pusher protocol) with Bearer authorization of
 * private channels. The rest of the app only sees this small interface, so tests can plug in a fake
 * and a missing Reverb configuration (local dev: BROADCAST_CONNECTION=log) degrades to polling.
 */
export type RealtimeState = 'connected' | 'connecting' | 'disconnected'

export interface RealtimeChannel {
  /** Event names are the `broadcastAs` names without a leading dot ("TableUpdated"). */
  on(event: string, handler: (payload: never) => void): void
  /** Called when the channel cannot be joined (e.g. 403 for a role without access). */
  onError(handler: () => void): void
  leave(): void
}

export interface RealtimeTransport {
  channel(name: string): RealtimeChannel
  onState(handler: (state: RealtimeState) => void): () => void
  state(): RealtimeState
  disconnect(): void
}

declare global {
  interface Window {
    /** Test hook: Playwright injects a fake transport here (ignored in production builds). */
    __HV_REALTIME__?: () => RealtimeTransport
  }
}

export function realtimeConfigured(): boolean {
  if (!import.meta.env.PROD && typeof window !== 'undefined' && window.__HV_REALTIME__) return true
  return Boolean(import.meta.env.VITE_REVERB_APP_KEY)
}

export function createTransport(): RealtimeTransport | null {
  if (!import.meta.env.PROD && typeof window !== 'undefined' && window.__HV_REALTIME__)
    return window.__HV_REALTIME__()
  const key = import.meta.env.VITE_REVERB_APP_KEY as string | undefined
  if (!key) return null

  const scheme = (import.meta.env.VITE_REVERB_SCHEME as string | undefined) ?? 'http'
  const host = (import.meta.env.VITE_REVERB_HOST as string | undefined) || window.location.hostname
  const port = Number(import.meta.env.VITE_REVERB_PORT || (scheme === 'https' ? 443 : 80))
  ;(window as unknown as { Pusher: typeof Pusher }).Pusher = Pusher

  const echo = new Echo({
    broadcaster: 'reverb',
    key,
    wsHost: host,
    wsPort: port,
    wssPort: port,
    forceTLS: scheme === 'https',
    enabledTransports: ['ws', 'wss'],
    authEndpoint: `${import.meta.env.VITE_API_URL ?? ''}/broadcasting/auth`,
    auth: {
      headers: {
        get Authorization() {
          return `Bearer ${localStorage.getItem(TOKEN_KEY) ?? ''}`
        },
        Accept: 'application/json',
      },
    },
  })

  const pusher = (echo.connector as unknown as { pusher: Pusher }).pusher
  const map = (s: string): RealtimeState =>
    s === 'connected'
      ? 'connected'
      : s === 'connecting' || s === 'initialized'
        ? 'connecting'
        : 'disconnected'
  const listeners = new Set<(s: RealtimeState) => void>()
  pusher.connection.bind('state_change', ({ current }: { current: string }) => {
    listeners.forEach((l) => l(map(current)))
  })

  return {
    channel(name) {
      const ch = echo.private(name)
      const errors: (() => void)[] = []
      ;(ch as unknown as { error: (cb: () => void) => void }).error?.(() =>
        errors.forEach((e) => e()),
      )
      return {
        on: (event, handler) => void ch.listen(`.${event}`, handler),
        onError: (h) => void errors.push(h),
        leave: () => echo.leave(name),
      }
    },
    onState(handler) {
      listeners.add(handler)
      return () => listeners.delete(handler)
    },
    state: () => map(pusher.connection.state),
    disconnect: () => echo.disconnect(),
  }
}
