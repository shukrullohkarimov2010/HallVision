import { idbStore } from '@/lib/idb'

/** What the service worker needs to answer an alert from a notification button (it has no localStorage). */
export interface SwSession {
  token: string | null
  org: string | null
  locale: string
}

export const swSessionStore = idbStore<SwSession>('hv-sw', 'session')

export async function syncSwSession(s: SwSession): Promise<void> {
  if (typeof indexedDB === 'undefined') return
  try {
    if (s.token) await swSessionStore.put('session', s)
    else await swSessionStore.delete('session')
  } catch {
    /* private mode: notification buttons then only open the app */
  }
}
