import { defineStore } from 'pinia'
import { ref, watch } from 'vue'
import type { ApiError } from '@/api/errors'

export type Theme = 'system' | 'light' | 'dark'
export interface Toast {
  id: number
  kind: 'success' | 'error' | 'info'
  text: string
  action?: { label: string; run: () => unknown }
  timeout: number
}

const THEME_KEY = 'hv_theme'
const SOUND_KEY = 'hv_sound'
const SIDEBAR_KEY = 'hv_sidebar'

function readTheme(): Theme {
  const t = localStorage.getItem(THEME_KEY)
  return t === 'light' || t === 'dark' ? t : 'system'
}

let seq = 0

export const useUiStore = defineStore('ui', () => {
  const theme = ref<Theme>(readTheme())
  /** Pages like the hall screen force dark regardless of the preference. */
  const forceDark = ref(false)
  const sound = ref(localStorage.getItem(SOUND_KEY) === '1')
  const sidebarCollapsed = ref(localStorage.getItem(SIDEBAR_KEY) === '1')
  const toasts = ref<Toast[]>([])
  const planError = ref<ApiError | null>(null)

  function systemDark(): boolean {
    return typeof window !== 'undefined' && typeof window.matchMedia === 'function'
      ? window.matchMedia('(prefers-color-scheme: dark)').matches
      : false
  }

  function applyTheme(): void {
    const dark =
      forceDark.value || theme.value === 'dark' || (theme.value === 'system' && systemDark())
    document.documentElement.classList.toggle('dark', dark)
  }

  function setTheme(t: Theme): void {
    theme.value = t
    localStorage.setItem(THEME_KEY, t)
  }

  function setSound(on: boolean): void {
    sound.value = on
    localStorage.setItem(SOUND_KEY, on ? '1' : '0')
  }

  function toggleSidebar(): void {
    sidebarCollapsed.value = !sidebarCollapsed.value
    localStorage.setItem(SIDEBAR_KEY, sidebarCollapsed.value ? '1' : '0')
  }

  function toast(
    text: string,
    kind: Toast['kind'] = 'info',
    action?: Toast['action'],
    timeout = 4500,
  ): number {
    const id = ++seq
    toasts.value.push({ id, kind, text, action, timeout })
    if (timeout > 0) setTimeout(() => dismiss(id), timeout)
    return id
  }

  function dismiss(id: number): void {
    toasts.value = toasts.value.filter((t) => t.id !== id)
  }

  watch([theme, forceDark], applyTheme)
  if (typeof window !== 'undefined' && typeof window.matchMedia === 'function') {
    window.matchMedia('(prefers-color-scheme: dark)').addEventListener?.('change', applyTheme)
  }

  return {
    theme,
    forceDark,
    sound,
    sidebarCollapsed,
    toasts,
    planError,
    applyTheme,
    setTheme,
    setSound,
    toggleSidebar,
    toast,
    dismiss,
  }
})
