/// <reference lib="webworker" />
/**
 * HallVision service worker (vite-plugin-pwa `injectManifest`), 05 §3.9:
 *  - precaches the app shell (`self.__WB_MANIFEST`) and serves it offline, `offline.html` as the last resort;
 *  - Web Push: shows the alert with the "accept" / "on my way" buttons;
 *  - notification click: answers the alert through the API with the token kept in IndexedDB, then opens the deep link.
 * Written without Workbox runtime imports on purpose: no extra dependencies, a few hundred lines to audit.
 */
import { idbStore } from '@/lib/idb'
import type { QueueItem } from '@/lib/actionQueue'
import { swSessionStore } from './session'

declare const self: ServiceWorkerGlobalScope & {
  __WB_MANIFEST: { url: string; revision: string | null }[]
}

const session = swSessionStore
const queue = idbStore<QueueItem>('hv-waiter', 'queue')

const ACTION_LABELS: Record<string, Record<string, string>> = {
  ru: { accept: 'Принял', on_my_way: 'Иду' },
  tg: { accept: 'Қабул кардам', on_my_way: 'Меравам' },
  en: { accept: 'Accept', on_my_way: 'On my way' },
}
const ACK_BY_ACTION: Record<string, 'accepted' | 'on_my_way'> = {
  accept: 'accepted',
  on_my_way: 'on_my_way',
}

/* ------------------------------ app shell ------------------------------ */

const manifest = self.__WB_MANIFEST ?? []
const shellUrls = [...new Set(manifest.map((m) => m.url))]
const hash = (s: string) => [...s].reduce((h, c) => (h * 31 + c.charCodeAt(0)) >>> 0, 7)
const SHELL_CACHE = `hv-shell-${hash(manifest.map((m) => `${m.url}@${m.revision ?? ''}`).join('|'))}`
const RUNTIME_CACHE = 'hv-runtime-v1'

self.addEventListener('install', (event) => {
  event.waitUntil(
    caches.open(SHELL_CACHE).then(async (cache) => {
      // one failing asset must not break the whole install
      await Promise.all(shellUrls.map((u) => cache.add(u).catch(() => undefined)))
    }),
  )
  // the new worker waits until the user taps "New version available" (message SKIP_WAITING)
})

self.addEventListener('activate', (event) => {
  event.waitUntil(
    (async () => {
      const names = await caches.keys()
      await Promise.all(
        names
          .filter((n) => n.startsWith('hv-shell-') && n !== SHELL_CACHE)
          .map((n) => caches.delete(n)),
      )
      await self.clients.claim()
    })(),
  )
})

self.addEventListener('message', (event) => {
  if (event.data?.type === 'SKIP_WAITING') void self.skipWaiting()
})

async function shellFallback(): Promise<Response> {
  const cached =
    (await caches.match('/index.html')) ??
    (await caches.match('/')) ??
    (await caches.match('/offline.html'))
  return (
    cached ?? new Response('Offline', { status: 503, headers: { 'Content-Type': 'text/plain' } })
  )
}

self.addEventListener('fetch', (event) => {
  const req = event.request
  if (req.method !== 'GET') return
  const url = new URL(req.url)
  if (url.origin !== self.location.origin) return
  // API, realtime auth and the dev server are never cached here
  if (url.pathname.startsWith('/api/') || url.pathname.startsWith('/broadcasting/')) return

  if (req.mode === 'navigate') {
    event.respondWith(fetch(req).catch(() => shellFallback()))
    return
  }

  event.respondWith(
    (async () => {
      const shell = await caches.match(req)
      if (shell) return shell
      try {
        const res = await fetch(req)
        if (res.ok && /\.(?:woff2?|png|svg|jpg|webp|css|js)$/.test(url.pathname)) {
          const cache = await caches.open(RUNTIME_CACHE)
          void cache.put(req, res.clone())
        }
        return res
      } catch {
        return (await caches.match(req)) ?? Response.error()
      }
    })(),
  )
})

/* ------------------------------- Web Push ------------------------------- */

interface PushPayload {
  title?: string
  body?: string
  tag?: string
  renotify?: boolean
  requireInteraction?: boolean
  actions?: { action: string; title?: string }[]
  data?: { notification_id?: string; deep_link?: string; table_id?: number } & Record<
    string,
    unknown
  >
}

self.addEventListener('push', (event) => {
  let payload: PushPayload = {}
  try {
    payload = event.data?.json() ?? {}
  } catch {
    payload = { title: 'HallVision', body: event.data?.text() }
  }
  event.waitUntil(
    (async () => {
      const locale = (await session.get('session').catch(() => undefined))?.locale ?? 'ru'
      const labels = ACTION_LABELS[locale] ?? ACTION_LABELS.ru
      const options: NotificationOptions & {
        renotify?: boolean
        actions?: unknown[]
        vibrate?: number[]
      } = {
        body: payload.body,
        tag: payload.tag,
        renotify: payload.renotify ?? true,
        requireInteraction: payload.requireInteraction ?? true,
        data: payload.data ?? {},
        icon: '/icons/icon-192.png',
        badge: '/icons/badge-72.png',
        vibrate: [200, 100, 200, 100, 400],
        actions: (payload.actions ?? []).map((a) => ({
          action: a.action,
          title: a.title ?? labels[a.action] ?? a.action,
        })),
      }
      await self.registration.showNotification(payload.title ?? 'HallVision', options)
    })(),
  )
})

/** Answers an alert from the notification button. Offline: the answer goes to the app's queue (sent on next open). */
async function ack(notificationId: string, action: 'accepted' | 'on_my_way'): Promise<void> {
  const s = await session.get('session').catch(() => undefined)
  if (!s?.token) return
  try {
    const res = await fetch(`/api/v1/notifications/${encodeURIComponent(notificationId)}/ack`, {
      method: 'POST',
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        Authorization: `Bearer ${s.token}`,
        ...(s.org ? { 'X-Organization-Id': s.org } : {}),
      },
      body: JSON.stringify({ action }),
    })
    if (res.status >= 500 || res.status === 429) throw new Error(String(res.status))
  } catch {
    const now = Date.now()
    await queue
      .put(`sw-${now}`, {
        id: `sw-${now}`,
        action: { kind: 'ack', notificationId, action },
        createdAt: now,
        attempts: 0,
      })
      .catch(() => undefined)
  }
}

async function openLink(link: string): Promise<void> {
  const target = new URL(link, self.location.origin).href
  const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true })
  for (const w of windows) {
    if ('focus' in w) {
      await w.focus()
      // the SPA navigates itself (no reload): the page listens for this message
      w.postMessage({ type: 'NAVIGATE', url: new URL(target).pathname })
      return
    }
  }
  await self.clients.openWindow(target)
}

self.addEventListener('notificationclick', (event) => {
  event.notification.close()
  const data = (event.notification.data ?? {}) as NonNullable<PushPayload['data']>
  const action = ACK_BY_ACTION[event.action]
  event.waitUntil(
    (async () => {
      if (action && data.notification_id) await ack(data.notification_id, action)
      await openLink(data.deep_link ?? '/waiter/notifications')
    })(),
  )
})
