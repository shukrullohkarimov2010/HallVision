import { ref, watch } from 'vue'
import type { Router } from 'vue-router'
import { i18n } from '@/i18n'
import { isNative } from '@/mobile/platform'
import { useAuthStore } from '@/stores/auth'
import { syncSwSession } from './session'

/** True when a new service worker is installed and waits for the user ("Доступна новая версия", 05 §3.9). */
export const updateAvailable = ref(false)
let updateSW: ((reloadPage?: boolean) => Promise<void>) | null = null

/** Registers the service worker, keeps its copy of the session fresh and routes notification clicks. */
export async function initPwa(router: Router): Promise<void> {
  // the native shell bundles the app itself and has its own push; a worker only adds trouble there
  if (typeof navigator === 'undefined' || !('serviceWorker' in navigator) || isNative()) return

  // loaded lazily: the virtual module only exists in the Vite build (not in unit tests)
  const { registerSW } = await import('virtual:pwa-register')
  updateSW = registerSW({
    immediate: true,
    onNeedRefresh: () => (updateAvailable.value = true),
  })

  // a notification click in an open window is handed to the SPA router (no page reload)
  navigator.serviceWorker.addEventListener('message', (e: MessageEvent) => {
    if (e.data?.type === 'NAVIGATE' && typeof e.data.url === 'string') void router.push(e.data.url)
  })

  const auth = useAuthStore()
  watch(
    () => [auth.token, auth.orgId, i18n.global.locale.value] as const,
    ([token, org, locale]) =>
      void syncSwSession({ token, org: org === null ? null : String(org), locale }),
    { immediate: true },
  )
}

export async function applyUpdate(): Promise<void> {
  updateAvailable.value = false
  await updateSW?.(true)
}
