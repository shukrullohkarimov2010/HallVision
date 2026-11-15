import { onBeforeUnmount, onMounted, ref } from 'vue'

/**
 * Screen Wake Lock (05 §3.3): keeps the TV from sleeping. The lock is released when the tab is hidden,
 * so it is requested again whenever the page becomes visible.
 */
export function useWakeLock() {
  const active = ref(false)
  const supported = typeof navigator !== 'undefined' && 'wakeLock' in navigator
  let sentinel: WakeLockSentinel | null = null

  async function request(): Promise<void> {
    if (!supported || document.visibilityState !== 'visible') return
    try {
      sentinel = await navigator.wakeLock.request('screen')
      active.value = true
      sentinel.addEventListener('release', () => (active.value = false))
    } catch {
      active.value = false
    }
  }

  function onVisible(): void {
    if (document.visibilityState === 'visible' && !active.value) void request()
  }

  onMounted(() => {
    void request()
    document.addEventListener('visibilitychange', onVisible)
  })
  onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', onVisible)
    void sentinel?.release()
    sentinel = null
  })

  return { active, supported, request }
}
