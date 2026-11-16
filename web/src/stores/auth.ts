import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { authApi } from '@/api/auth'
import { ORG_KEY, TOKEN_KEY } from '@/api/http'
import type { AuthPayload, OrganizationRef, User } from '@/api/types'
import { isLocale, setLocale } from '@/i18n'
import {
  can as canDo,
  homeFor,
  rolesFor,
  type Ability,
  type PermissionSubject,
} from '@/lib/permissions'

const IMPERSONATOR_KEY = 'hv_impersonator'

function read(key: string): string | null {
  try {
    return localStorage.getItem(key)
  } catch {
    return null
  }
}
function write(key: string, value: string | null): void {
  try {
    if (value === null) localStorage.removeItem(key)
    else localStorage.setItem(key, value)
  } catch {
    /* storage unavailable */
  }
}

export const useAuthStore = defineStore('auth', () => {
  const token = ref<string | null>(read(TOKEN_KEY))
  const user = ref<User | null>(null)
  const organizations = ref<OrganizationRef[]>([])
  const orgId = ref<number | null>(read(ORG_KEY) ? Number(read(ORG_KEY)) : null)
  const loaded = ref(false)
  /** Set while a super admin is signed in as someone else (05 §3.12). */
  const impersonator = ref<{ token: string; name: string; expiresAt?: string } | null>(
    read(IMPERSONATOR_KEY)
      ? (JSON.parse(read(IMPERSONATOR_KEY) as string) as {
          token: string
          name: string
          expiresAt?: string
        })
      : null,
  )

  const isAuthenticated = computed(() => token.value !== null)
  const currentOrg = computed(() => organizations.value.find((o) => o.id === orgId.value) ?? null)
  const needsOrgChoice = computed(() => organizations.value.length > 1 && currentOrg.value === null)
  const subject = computed<PermissionSubject>(() => ({
    isSuperAdmin: user.value?.is_super_admin ?? false,
    memberships: user.value?.memberships ?? [],
    organizationId: orgId.value,
  }))
  const roles = computed(() => rolesFor(subject.value))

  function setToken(value: string | null): void {
    token.value = value
    write(TOKEN_KEY, value)
  }

  function selectOrg(id: number | null): void {
    orgId.value = id
    write(ORG_KEY, id === null ? null : String(id))
  }

  function apply(payload: AuthPayload): void {
    if (payload.token) setToken(payload.token)
    if (payload.user) {
      user.value = payload.user
      if (isLocale(payload.user.locale)) setLocale(payload.user.locale)
    }
    if (payload.organizations) {
      organizations.value = payload.organizations
      const stillMember = payload.organizations.some((o) => o.id === orgId.value)
      if (!stillMember)
        selectOrg(payload.organizations.length === 1 ? payload.organizations[0].id : null)
    }
    loaded.value = true
  }

  /** Returns the 2FA challenge id when a second step is needed. */
  async function login(login: string, password: string): Promise<string | null> {
    const payload = await authApi.login(login, password)
    if (payload.requires_two_factor) return payload.challenge_id ?? null
    apply(payload)
    return null
  }

  async function verifyTwoFactor(challengeId: string, code: string): Promise<void> {
    apply(await authApi.verifyTwoFactor(challengeId, code))
  }

  async function fetchMe(): Promise<void> {
    if (!token.value) return
    apply(await authApi.me())
  }

  /** Loads the user once per app start (guards call it). */
  async function ensureLoaded(): Promise<void> {
    if (loaded.value || !token.value) return
    try {
      await fetchMe()
    } catch {
      // 401 already cleared the token through the interceptor; other errors keep the session for a retry
      if (!read(TOKEN_KEY)) clear()
    }
  }

  function clear(): void {
    setToken(null)
    user.value = null
    organizations.value = []
    loaded.value = false
    selectOrg(null)
    impersonator.value = null
    write(IMPERSONATOR_KEY, null)
  }

  async function logout(): Promise<void> {
    if (impersonator.value) {
      await stopImpersonation()
      return
    }
    try {
      if (token.value) await authApi.logout()
    } catch {
      /* the token may already be invalid */
    }
    clear()
  }

  function startImpersonation(newToken: string, expiresAt?: string): void {
    if (!token.value || !user.value) return
    impersonator.value = { token: token.value, name: user.value.name, expiresAt }
    write(IMPERSONATOR_KEY, JSON.stringify(impersonator.value))
    setToken(newToken)
    selectOrg(null)
    loaded.value = false
  }

  async function stopImpersonation(): Promise<void> {
    const back = impersonator.value
    impersonator.value = null
    write(IMPERSONATOR_KEY, null)
    if (back) {
      setToken(back.token)
      selectOrg(null)
      loaded.value = false
      await ensureLoaded()
    }
  }

  function can(ability: Ability, venueId?: number | null): boolean {
    return canDo(subject.value, ability, venueId)
  }

  function home(firstVenueId: number | null = null): string {
    return homeFor(subject.value, firstVenueId)
  }

  return {
    token,
    user,
    organizations,
    orgId,
    loaded,
    impersonator,
    isAuthenticated,
    currentOrg,
    needsOrgChoice,
    subject,
    roles,
    setToken,
    selectOrg,
    apply,
    login,
    verifyTwoFactor,
    fetchMe,
    ensureLoaded,
    clear,
    logout,
    startImpersonation,
    stopImpersonation,
    can,
    home,
  }
})
