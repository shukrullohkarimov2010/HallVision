import { Capacitor } from '@capacitor/core'

/** True inside the Capacitor iOS/Android shell (false in a normal browser and in the PWA). */
export function isNative(): boolean {
  try {
    return Capacitor.isNativePlatform()
  } catch {
    return false
  }
}

export function nativePlatform(): 'ios' | 'android' | null {
  if (!isNative()) return null
  const p = Capacitor.getPlatform()
  return p === 'ios' || p === 'android' ? p : null
}
