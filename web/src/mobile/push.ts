import type { PushNotificationsPlugin } from '@capacitor/push-notifications'
import type { PushTokenInput } from '@/api/push'
import type { AckAction } from '@/api/types'
import { normalizeDeepLink } from './deepLinks'

/** The part of `@capacitor/push-notifications` the app uses; the real plugin and test doubles both fit. */
export type NativePushPlugin = Pick<
  PushNotificationsPlugin,
  'requestPermissions' | 'register' | 'addListener' | 'createChannel'
>

export interface NativePushDeps {
  plugin: NativePushPlugin
  platform: 'ios' | 'android'
  /** `POST /devices/push-token` */
  registerToken: (body: PushTokenInput) => Promise<void>
  navigate: (path: string) => void
  /** Answers an alert (`POST /notifications/{id}/ack`), used by notification buttons. */
  answer: (notificationId: string, action: AckAction) => Promise<void>
  /** A push arrived while the app is open (vibration, chime, refresh of the alert feed). */
  onForeground?: (data: Record<string, unknown>) => void
  deviceName?: string
}

/** Android channel for alerts (05 §3.9): maximum importance, custom sound, vibration. */
export const ALERT_CHANNEL = {
  id: 'alerts',
  name: 'Alerts',
  description: 'Guests are waiting, cleaning and device alerts',
  importance: 5,
  visibility: 1,
  sound: 'alert.wav',
  vibration: true,
} as const

/** Action ids sent by notification buttons → API actions (03 §7). */
const ACTIONS: Record<string, AckAction> = { accept: 'accepted', on_my_way: 'on_my_way' }

export type NativePushResult = 'enabled' | 'denied' | 'failed'

/**
 * Registers the device for push (05 §3.9): asks permission, creates the Android `alerts` channel, sends the
 * FCM/APNs token to `POST /devices/push-token` (`platform=ios|android`) and routes taps and buttons:
 * a button answers the alert, every tap opens `data.deep_link`.
 */
export async function setupNativePush(deps: NativePushDeps): Promise<NativePushResult> {
  const { plugin, platform } = deps
  try {
    await plugin.addListener('registration', (token) => {
      void deps
        .registerToken({ platform, token: token.value, device_name: deps.deviceName })
        .catch(() => undefined)
    })
    await plugin.addListener('registrationError', () => undefined)
    await plugin.addListener('pushNotificationReceived', (n) => deps.onForeground?.(n.data ?? {}))
    await plugin.addListener('pushNotificationActionPerformed', (e) => {
      const data = (e.notification?.data ?? {}) as Record<string, unknown>
      const action = ACTIONS[e.actionId]
      const id = typeof data.notification_id === 'string' ? data.notification_id : null
      const link = normalizeDeepLink(data.deep_link)
      void (async () => {
        if (action && id) await deps.answer(id, action).catch(() => undefined)
        if (link) deps.navigate(link)
      })()
    })

    if (platform === 'android') await plugin.createChannel({ ...ALERT_CHANNEL })

    const perm = await plugin.requestPermissions()
    if (perm.receive !== 'granted') return 'denied'
    await plugin.register()
    return 'enabled'
  } catch {
    return 'failed'
  }
}
