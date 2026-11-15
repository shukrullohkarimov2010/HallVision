import { createPinia, setActivePinia } from 'pinia'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import type { AuthPayload, Role } from '@/api/types'

const payload = (role: Role, orgs = 1): AuthPayload => ({
  requires_two_factor: false,
  user: {
    id: 1,
    name: 'Test',
    email: 't@x.kz',
    locale: 'ru',
    is_super_admin: false,
    memberships: Array.from({ length: orgs }, (_, i) => ({
      organization_id: i + 1,
      venue_id: null,
      role,
    })),
  },
  organizations: Array.from({ length: orgs }, (_, i) => ({
    id: i + 1,
    name: `Org ${i + 1}`,
    plan: 'pro',
    status: 'active' as const,
  })),
})

let me: AuthPayload = payload('owner')
vi.mock('@/api/auth', () => ({
  authApi: {
    me: vi.fn(async () => me),
    login: vi.fn(),
    logout: vi.fn(async () => undefined),
    updateMe: vi.fn(),
  },
}))
vi.mock('@/api/venues', () => ({
  venuesApi: { list: vi.fn(async () => [{ id: 3, name: 'V', timezone: 'Asia/Almaty' }]) },
  orgApi: { show: vi.fn(async () => null) },
}))

async function freshRouter() {
  const { router } = await import('@/router')
  return router
}

describe('router guards (05 §2)', () => {
  beforeEach(async () => {
    setActivePinia(createPinia())
    localStorage.clear()
    me = payload('owner')
    const router = await freshRouter()
    await router.replace('/login').catch(() => undefined)
  })

  it('redirects guests to /login with the redirect param', async () => {
    const router = await freshRouter()
    await router.push('/dashboard')
    expect(router.currentRoute.value.path).toBe('/login')
    expect(router.currentRoute.value.query.redirect).toBe('/dashboard')
  })

  it('lets an owner open /dashboard', async () => {
    localStorage.setItem('hv_token', 't')
    const { useAuthStore } = await import('@/stores/auth')
    useAuthStore().setToken('t')
    const router = await freshRouter()
    await router.push('/dashboard')
    expect(router.currentRoute.value.path).toBe('/dashboard')
  })

  it('sends a waiter away from analytics to /403 and from / to /waiter', async () => {
    me = payload('waiter')
    const { useAuthStore } = await import('@/stores/auth')
    useAuthStore().setToken('t')
    const router = await freshRouter()
    await router.push('/venues/3/analytics/occupancy')
    expect(router.currentRoute.value.path).toBe('/403')
    await router.push('/')
    expect(router.currentRoute.value.path).toBe('/waiter')
  })

  it('asks for the organization when the user belongs to several', async () => {
    me = payload('owner', 2)
    const { useAuthStore } = await import('@/stores/auth')
    useAuthStore().setToken('t')
    const router = await freshRouter()
    await router.push('/dashboard')
    expect(router.currentRoute.value.path).toBe('/select-org')
  })

  it('keeps /admin for super admins only', async () => {
    const { useAuthStore } = await import('@/stores/auth')
    useAuthStore().setToken('t')
    const router = await freshRouter()
    await router.push('/admin/organizations')
    expect(router.currentRoute.value.path).toBe('/403')
  })
})
