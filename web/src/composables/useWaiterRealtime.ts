import { onBeforeUnmount, onMounted, type Ref } from 'vue'
import type { AppNotification } from '@/api/types'
import { playAlert } from '@/lib/sound'
import { createTransport, type RealtimeChannel, type RealtimeTransport } from '@/realtime/echo'
import { useAuthStore } from '@/stores/auth'
import { useNotificationsStore } from '@/stores/notifications'
import { useUiStore } from '@/stores/ui'
import { useVenueRealtime } from './useVenueRealtime'

/** Vibration pattern for a new alert (05 §3.9): two short pulses and a long one. */
export const ALERT_VIBRATION = [200, 100, 200, 100, 400]

export function notifyDevice(): void {
  if (typeof navigator !== 'undefined' && typeof navigator.vibrate === 'function')
    navigator.vibrate(ALERT_VIBRATION)
  if (useUiStore().sound) playAlert()
}

/**
 * Realtime of the waiter app: the venue tables (shared hall store, with polling fallback) plus the personal channel
 * `private-user.{id}` whose `NotificationCreated` duplicates the push while the app is open (03 §11).
 */
export function useWaiterRealtime(venueId: Ref<number>) {
  const { reload } = useVenueRealtime(venueId)
  const auth = useAuthStore()
  const notifications = useNotificationsStore()
  let transport: RealtimeTransport | null = null
  let channel: RealtimeChannel | null = null

  onMounted(() => {
    const userId = auth.user?.id
    transport = createTransport()
    if (!transport || !userId) return
    channel = transport.channel(`user.${userId}`)
    channel.on('NotificationCreated', ((p: { notification: AppNotification }) => {
      if (p?.notification && notifications.receive(p.notification)) notifyDevice()
    }) as (p: never) => void)
    channel.onError(() => undefined)
  })
  onBeforeUnmount(() => {
    channel?.leave()
    channel = null
    transport?.disconnect()
    transport = null
  })
  return { reload }
}
