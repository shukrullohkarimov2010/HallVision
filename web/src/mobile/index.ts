import { registerPlugin } from '@capacitor/core'
import { watch } from 'vue'
import type { Router } from 'vue-router'
import { pushApi } from '@/api/push'
import { notificationsApi } from '@/api/waiter'
import { notifyDevice } from '@/composables/useWaiterRealtime'
import { deviceName } from '@/lib/push'
import { useAuthStore } from '@/stores/auth'
import { useNotificationsStore } from '@/stores/notifications'
import { initDeepLinks, type AppPlugin } from './deepLinks'
import { nativePlatform } from './platform'
import { setupNativePush } from './push'

const TOKEN_KEY = 'hv_native_push_token'

/** Sign-out on a phone: detach this device from the account while the session is still valid (best effort). */
export async function detachNativePush(): Promise<void> {
  const token = localStorage.getItem(TOKEN_KEY)
  if (!token) return
  localStorage.removeItem(TOKEN_KEY)
  await pushApi.unregister(token).catch(() => undefined)
}

/**
 * Entry point of the Capacitor shell (no-op in a browser): deep links, and push registration once somebody who
 * works the floor is signed in. The token is remembered so sign-out can detach this phone from the account.
 */
export async function initMobile(router: Router): Promise<void> {
  const platform = nativePlatform()
  if (!platform) return
  document.documentElement.classList.add('native')

  const { PushNotifications } = await import('@capacitor/push-notifications')
  const auth = useAuthStore()
  const notifications = useNotificationsStore()

  // `@capacitor/app` is resolved by name at run time: the native plugin ships with the platform project
  void initDeepLinks(registerPlugin<AppPlugin>('App'), (path) => void router.push(path)).catch(
    () => undefined,
  )

  let registered = false
  watch(
    () => [auth.token, auth.user?.id] as const,
    async ([token, userId]) => {
      if (!token || !userId) {
        registered = false
        return
      }
      if (registered) return
      registered = true
      await setupNativePush({
        plugin: PushNotifications,
        platform,
        deviceName: deviceName(),
        registerToken: async (body) => {
          localStorage.setItem(TOKEN_KEY, body.token)
          await pushApi.register(body)
        },
        navigate: (path) => void router.push(path),
        answer: async (id, action) => void (await notificationsApi.ack(id, action)),
        onForeground: () => {
          notifyDevice()
          void notifications.load()
        },
      })
    },
    { immediate: true },
  )
}
