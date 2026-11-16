import { onBeforeUnmount, onMounted, ref } from 'vue'

interface BeforeInstallPromptEvent extends Event {
  prompt: () => Promise<void>
  userChoice: Promise<{ outcome: 'accepted' | 'dismissed' }>
}

/** "Install the app" (05 §1 `useInstallPrompt`): captures `beforeinstallprompt` so the UI can offer its own button. */
export function useInstallPrompt() {
  const available = ref(false)
  const installed = ref(
    typeof window !== 'undefined' &&
      typeof window.matchMedia === 'function' &&
      window.matchMedia('(display-mode: standalone)').matches,
  )
  let deferred: BeforeInstallPromptEvent | null = null

  function onPrompt(e: Event): void {
    e.preventDefault()
    deferred = e as BeforeInstallPromptEvent
    available.value = true
  }
  function onInstalled(): void {
    installed.value = true
    available.value = false
    deferred = null
  }

  onMounted(() => {
    window.addEventListener('beforeinstallprompt', onPrompt)
    window.addEventListener('appinstalled', onInstalled)
  })
  onBeforeUnmount(() => {
    window.removeEventListener('beforeinstallprompt', onPrompt)
    window.removeEventListener('appinstalled', onInstalled)
  })

  async function install(): Promise<boolean> {
    if (!deferred) return false
    await deferred.prompt()
    const choice = await deferred.userChoice
    deferred = null
    available.value = false
    return choice.outcome === 'accepted'
  }

  return { available, installed, install }
}
