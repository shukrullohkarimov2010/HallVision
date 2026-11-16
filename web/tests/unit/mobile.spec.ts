import { describe, expect, it, vi } from 'vitest'
import { initDeepLinks, normalizeDeepLink, type AppPlugin } from '@/mobile/deepLinks'
import { ALERT_CHANNEL, setupNativePush, type NativePushPlugin } from '@/mobile/push'

/** Test double of `@capacitor/push-notifications`: records listeners so tests can fire native events. */
function fakePlugin(permission: 'granted' | 'denied' | 'prompt' = 'granted') {
  const handlers: Record<string, (p: never) => void> = {}
  const plugin = {
    requestPermissions: vi.fn(async () => ({ receive: permission })),
    register: vi.fn(async () => undefined),
    createChannel: vi.fn(async () => undefined),
    addListener: vi.fn(async (event: string, fn: (p: never) => void) => {
      handlers[event] = fn
      return { remove: async () => undefined }
    }),
  }
  return {
    plugin: plugin as unknown as NativePushPlugin,
    mock: plugin,
    fire: (e: string, p: unknown) => handlers[e](p as never),
  }
}

const deps = (over: Record<string, unknown> = {}) => ({
  platform: 'android' as const,
  registerToken: vi.fn(async () => undefined),
  navigate: vi.fn(),
  answer: vi.fn(async () => undefined),
  deviceName: 'Pixel',
  ...over,
})

describe('native push registration (Capacitor)', () => {
  it('asks permission, creates the alerts channel and posts the token with platform=android', async () => {
    const f = fakePlugin()
    const d = deps()
    expect(await setupNativePush({ plugin: f.plugin, ...d })).toBe('enabled')
    expect(f.mock.createChannel).toHaveBeenCalledWith(
      expect.objectContaining({ id: 'alerts', importance: 5, sound: 'alert.wav' }),
    )
    expect(ALERT_CHANNEL.importance).toBe(5)
    expect(f.mock.register).toHaveBeenCalledOnce()

    f.fire('registration', { value: 'fcm-token-1' })
    await vi.waitFor(() =>
      expect(d.registerToken).toHaveBeenCalledWith({
        platform: 'android',
        token: 'fcm-token-1',
        device_name: 'Pixel',
      }),
    )
  })

  it('uses platform=ios and no Android channel on iOS', async () => {
    const f = fakePlugin()
    const d = deps({ platform: 'ios' })
    await setupNativePush({ plugin: f.plugin, ...d })
    expect(f.mock.createChannel).not.toHaveBeenCalled()
    f.fire('registration', { value: 'apns-token' })
    await vi.waitFor(() =>
      expect(d.registerToken).toHaveBeenCalledWith(
        expect.objectContaining({ platform: 'ios', token: 'apns-token' }),
      ),
    )
  })

  it('does not register when permission is denied', async () => {
    const f = fakePlugin('denied')
    expect(await setupNativePush({ plugin: f.plugin, ...deps() })).toBe('denied')
    expect(f.mock.register).not.toHaveBeenCalled()
  })

  it('a notification button answers the alert and opens the deep link', async () => {
    const f = fakePlugin()
    const d = deps()
    await setupNativePush({ plugin: f.plugin, ...d })
    f.fire('pushNotificationActionPerformed', {
      actionId: 'accept',
      notification: { data: { notification_id: 'n-9', deep_link: '/waiter/tables/12' } },
    })
    await vi.waitFor(() => expect(d.navigate).toHaveBeenCalledWith('/waiter/tables/12'))
    expect(d.answer).toHaveBeenCalledWith('n-9', 'accepted')
  })

  it('a plain tap only opens the deep link; foreign links are ignored', async () => {
    const f = fakePlugin()
    const d = deps()
    await setupNativePush({ plugin: f.plugin, ...d })
    f.fire('pushNotificationActionPerformed', {
      actionId: 'tap',
      notification: { data: { notification_id: 'n-1', deep_link: '/waiter/tables/3' } },
    })
    await vi.waitFor(() => expect(d.navigate).toHaveBeenCalledWith('/waiter/tables/3'))
    expect(d.answer).not.toHaveBeenCalled()

    d.navigate.mockClear()
    f.fire('pushNotificationActionPerformed', {
      actionId: 'tap',
      notification: { data: { deep_link: 'https://evil.example/phish' } },
    })
    await new Promise((r) => setTimeout(r, 10))
    expect(d.navigate).not.toHaveBeenCalled()
  })

  it('reports a failure instead of throwing', async () => {
    const f = fakePlugin()
    f.mock.requestPermissions.mockRejectedValueOnce(new Error('boom'))
    expect(await setupNativePush({ plugin: f.plugin, ...deps() })).toBe('failed')
  })
})

describe('deep links', () => {
  it('accepts in-app paths, custom scheme and https links of the app', () => {
    expect(normalizeDeepLink('/waiter/tables/12')).toBe('/waiter/tables/12')
    expect(normalizeDeepLink('hallvision://waiter/tables/12')).toBe('/waiter/tables/12')
    expect(normalizeDeepLink('https://app.hallvision.kz/waiter/notifications?x=1')).toBe(
      '/waiter/notifications?x=1',
    )
    expect(normalizeDeepLink('/venues/3/setup')).toBe('/venues/3/setup')
  })
  it('rejects everything else', () => {
    for (const bad of ['//evil.com/x', 'javascript:alert(1)', 'https://x.test/login', '', null, 5])
      expect(normalizeDeepLink(bad)).toBeNull()
  })
  it('opens the launch URL and later appUrlOpen events', async () => {
    let handler: (e: { url: string }) => void = () => undefined
    const app: AppPlugin = {
      addListener: async (_e, fn) => {
        handler = fn
        return { remove: async () => undefined }
      },
      getLaunchUrl: async () => ({ url: 'hallvision://waiter/shift' }),
    }
    const navigate = vi.fn()
    await initDeepLinks(app, navigate)
    expect(navigate).toHaveBeenCalledWith('/waiter/shift')
    handler({ url: 'https://app.hallvision.kz/waiter/tables/5' })
    expect(navigate).toHaveBeenLastCalledWith('/waiter/tables/5')
  })
})
