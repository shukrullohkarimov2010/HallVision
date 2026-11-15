import { del, get, patch, post } from './http'
import type { AuthPayload, Invitation, Locale, Role } from './types'

const device = (): string => {
  const ua = typeof navigator !== 'undefined' ? navigator.userAgent : ''
  const m = /(Edg|Chrome|Firefox|Safari)\//.exec(ua)
  return m ? m[1] : 'web'
}

export const authApi = {
  login: (login: string, password: string) =>
    post<AuthPayload>('/auth/login', { login, password, device_name: device() }, { silent: true }),
  verifyTwoFactor: (challenge_id: string, code: string) =>
    post<AuthPayload>('/auth/two-factor/verify', { challenge_id, code }, { silent: true }),
  register: (body: {
    name: string
    email: string
    password: string
    organization_name: string
    country: string
    timezone: string
  }) => post<AuthPayload>('/auth/register', { ...body, device_name: device() }, { silent: true }),
  logout: () => post<void>('/auth/logout', undefined, { silent: true }),
  me: () => get<AuthPayload>('/auth/me'),
  updateMe: (body: {
    name?: string
    locale?: Locale
    password?: string
    password_confirmation?: string
    current_password?: string
  }) => patch<AuthPayload>('/auth/me', body, { silent: true }),
  forgot: (login: string) => post<void>('/auth/password/forgot', { login }, { silent: true }),
  reset: (body: {
    token: string
    login: string
    password: string
    password_confirmation?: string
  }) => post<void>('/auth/password/reset', body, { silent: true }),
  enable2fa: () => post<{ secret: string; otpauth_url: string }>('/auth/two-factor/enable'),
  confirm2fa: (code: string) =>
    post<{ recovery_codes: string[] }>('/auth/two-factor/confirm', { code }, { silent: true }),
  disable2fa: (password: string) => del('/auth/two-factor', { data: { password }, silent: true }),
  invitation: (token: string) =>
    get<Invitation>(`/invitations/${encodeURIComponent(token)}`, { silent: true }),
  acceptInvitation: (token: string, body: { name: string; password: string }) =>
    post<AuthPayload>(
      `/invitations/${encodeURIComponent(token)}/accept`,
      { ...body, device_name: device() },
      { silent: true },
    ),
  invite: (body: { venue_id?: number | null; email?: string; phone?: string; role: Role }) =>
    post<Invitation>('/invitations', body, { silent: true }),
}
