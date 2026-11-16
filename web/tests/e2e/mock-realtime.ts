import type { Page } from '@playwright/test'

/**
 * Replaces the Echo transport with an in-page fake (hook `window.__HV_REALTIME__`, src/realtime/echo.ts) so tests can
 * push socket events: `emitSocket(page, 'user.1', 'NotificationCreated', {...})`.
 */
export async function fakeRealtime(
  page: Page,
  initial: 'connected' | 'disconnected' = 'connected',
) {
  await page.addInitScript((start) => {
    type Fn = (p: unknown) => void
    const handlers: Record<string, Record<string, Fn[]>> = {}
    const listeners = new Set<(s: string) => void>()
    let state: string = start
    const w = window as unknown as Record<string, unknown>
    w.__hvChannels = [] as string[]
    w.__HV_REALTIME__ = () => ({
      channel(name: string) {
        ;(w.__hvChannels as string[]).push(name)
        return {
          on(event: string, fn: Fn) {
            ;((handlers[name] ??= {})[event] ??= []).push(fn)
          },
          onError() {},
          leave() {
            delete handlers[name]
          },
        }
      },
      onState(fn: (s: string) => void) {
        listeners.add(fn)
        return () => listeners.delete(fn)
      },
      state: () => state,
      disconnect() {},
    })
    w.__hvEmit = (channel: string, event: string, payload: unknown) =>
      (handlers[channel]?.[event] ?? []).forEach((f) => f(payload))
    w.__hvSetState = (s: string) => {
      state = s
      listeners.forEach((f) => f(s))
    }
  }, initial)
}

export const emitSocket = (page: Page, channel: string, event: string, payload: unknown) =>
  page.evaluate(
    ([c, e, p]) =>
      (window as unknown as { __hvEmit: (c: string, e: string, p: unknown) => void }).__hvEmit(
        c,
        e,
        p,
      ),
    [channel, event, payload] as const,
  )
