import { pushApi, type PushTokenInput } from '@/api/push'

/** Web Push helpers (05 §3.9): permission, VAPID subscription and registration of the endpoint on the server. */
export function pushSupported(): boolean {
  return (
    typeof window !== 'undefined' &&
    'serviceWorker' in navigator &&
    'PushManager' in window &&
    'Notification' in window
  )
}

export function pushPermission(): NotificationPermission | 'unsupported' {
  return pushSupported() ? Notification.permission : 'unsupported'
}

/** VAPID public key (URL-safe base64) → bytes for `pushManager.subscribe`. */
export function urlBase64ToUint8Array(base64: string): Uint8Array<ArrayBuffer> {
  const padding = '='.repeat((4 - (base64.length % 4)) % 4)
  const raw = atob((base64 + padding).replace(/-/g, '+').replace(/_/g, '/'))
  const out = new Uint8Array(new ArrayBuffer(raw.length))
  for (let i = 0; i < raw.length; i++) out[i] = raw.charCodeAt(i)
  return out
}

export function deviceName(
  ua = typeof navigator !== 'undefined' ? navigator.userAgent : '',
): string {
  const browser = /Edg\//.test(ua)
    ? 'Edge'
    : /Firefox\//.test(ua)
      ? 'Firefox'
      : /Chrome\//.test(ua)
        ? 'Chrome'
        : /Safari\//.test(ua)
          ? 'Safari'
          : 'Browser'
  const os = /Android/.test(ua)
    ? 'Android'
    : /iPhone|iPad/.test(ua)
      ? 'iOS'
      : /Windows/.test(ua)
        ? 'Windows'
        : /Mac OS/.test(ua)
          ? 'macOS'
          : /Linux/.test(ua)
            ? 'Linux'
            : ''
  return `${browser}${os ? ` / ${os}` : ''}`
}

/** The body of `POST /devices/push-token` for a browser subscription (the endpoint is the unique token). */
export function toTokenPayload(sub: PushSubscriptionJSON, name = deviceName()): PushTokenInput {
  return {
    platform: 'web',
    token: sub.endpoint ?? '',
    subscription: {
      endpoint: sub.endpoint ?? '',
      keys: { p256dh: sub.keys?.p256dh ?? '', auth: sub.keys?.auth ?? '' },
    },
    device_name: name,
  }
}

export type EnableResult = 'enabled' | 'denied' | 'unsupported' | 'no_key' | 'failed'

/** Asks for permission, subscribes with the VAPID key and registers the subscription on the server. */
export async function enableWebPush(
  vapidKey: string | undefined = import.meta.env.VITE_VAPID_PUBLIC_KEY,
): Promise<EnableResult> {
  if (!pushSupported()) return 'unsupported'
  if (!vapidKey) return 'no_key'
  try {
    const permission = await Notification.requestPermission()
    if (permission !== 'granted') return 'denied'
    const reg = await navigator.serviceWorker.ready
    const sub =
      (await reg.pushManager.getSubscription()) ??
      (await reg.pushManager.subscribe({
        userVisibleOnly: true,
        applicationServerKey: urlBase64ToUint8Array(vapidKey),
      }))
    await pushApi.register(toTokenPayload(sub.toJSON()))
    return 'enabled'
  } catch {
    return 'failed'
  }
}

/** Sign-out: forget the subscription on the server so a shared phone stops receiving the previous user's alerts. */
export async function disableWebPush(): Promise<void> {
  if (!pushSupported()) return
  try {
    const reg = await navigator.serviceWorker.getRegistration()
    const sub = await reg?.pushManager.getSubscription()
    if (!sub) return
    await pushApi.unregister(sub.endpoint)
    await sub.unsubscribe()
  } catch {
    /* best effort */
  }
}
