import { del, get, http, patch, post } from './http'
import type { Invitation, Paginated, Role } from './types'

/** `GET /team` item (backend `TeamController::describe`). */
export interface TeamMember {
  id: number
  user: { id: number; name: string; email: string | null; phone: string | null }
  venue_id: number | null
  role: Role
  created_at: string | null
}

export interface InviteInput {
  venue_id?: number | null
  email?: string
  phone?: string
  role: Role
}

export const teamApi = {
  /** Members with access to the venue (own memberships and organization-wide ones). */
  async list(venueId: number | null): Promise<TeamMember[]> {
    const out: TeamMember[] = []
    for (let page = 1; page <= 20; page++) {
      const res = await http.get<Paginated<TeamMember>>('/team', {
        params: { venue_id: venueId ?? undefined, page, per_page: 100 },
      })
      out.push(...res.data.data)
      if (page >= (res.data.meta?.last_page ?? 1)) break
    }
    return out
  },
  setRole: (id: number, role: Role) => patch<TeamMember>(`/team/${id}`, { role }, { silent: true }),
  remove: (id: number) => del(`/team/${id}`, { silent: true }),
  invite: (body: InviteInput) => post<Invitation>('/invitations', body, { silent: true }),
  show: (token: string) => get<Invitation>(`/invitations/${token}`),
}
