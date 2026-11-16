/**
 * Deep links of the native app (05 §3.9): a push tap carries `data.deep_link` (`/waiter/tables/12`), and the OS can
 * open `https://app.hallvision…/waiter/tables/12` or `hallvision://waiter/tables/12` (see web/mobile/README.md).
 */
const INTERNAL_PREFIXES = ['/waiter', '/venues/', '/hall/', '/organization', '/profile']

/**
 * Turns anything we may receive (path, custom-scheme URL, https URL) into an in-app path, or null when it is not
 * one of ours (never navigate to an arbitrary external target taken from a push payload).
 */
export function normalizeDeepLink(raw: unknown): string | null {
  if (typeof raw !== 'string' || !raw.trim()) return null
  let path: string
  const value = raw.trim()
  if (value.startsWith('/') && !value.startsWith('//')) path = value
  else {
    try {
      const url = new URL(value)
      if (url.protocol === 'hallvision:')
        path = `/${url.host}${url.pathname}`.replace(/\/+$/, '') + url.search
      else if (url.protocol === 'https:' || url.protocol === 'http:')
        path = url.pathname + url.search
      else return null
    } catch {
      return null
    }
  }
  return INTERNAL_PREFIXES.some((p) => path === p || path.startsWith(p)) ? path : null
}

/** The subset of `@capacitor/app` we use (the plugin is resolved at run time, see `initDeepLinks`). */
export interface AppPlugin {
  addListener(
    event: 'appUrlOpen',
    handler: (e: { url: string }) => void,
  ): Promise<{ remove: () => Promise<void> }> | { remove: () => Promise<void> }
  getLaunchUrl?: () => Promise<{ url?: string } | undefined>
}

export async function initDeepLinks(
  app: AppPlugin,
  navigate: (path: string) => void,
): Promise<void> {
  const open = (url: string | undefined) => {
    const path = normalizeDeepLink(url)
    if (path) navigate(path)
  }
  await app.addListener('appUrlOpen', (e) => open(e.url))
  try {
    open((await app.getLaunchUrl?.())?.url)
  } catch {
    /* no launch URL */
  }
}
