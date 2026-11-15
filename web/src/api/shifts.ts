import { getAll, post, put } from './http'

export interface ShiftAssignment {
  id?: number
  user_id?: number
  zone_id: number | null
  table_id: number | null
}

/** Shift resource (backend `ShiftController::describe`). */
export interface ShiftDto {
  id: number
  venue_id: number
  user: { id: number; name: string | null }
  started_at: string
  ended_at: string | null
  is_active: boolean
  assignments: ShiftAssignment[]
}

export const shiftsApi = {
  list: (venueId: number, params: { active?: boolean; user_id?: number } = {}) =>
    getAll<ShiftDto>(`/venues/${venueId}/shifts`, {
      active: params.active ? 1 : undefined,
      user_id: params.user_id,
    }),
  start: (venueId: number, userId?: number) =>
    post<ShiftDto>(`/venues/${venueId}/shifts/start`, userId ? { user_id: userId } : undefined, {
      silent: true,
    }),
  end: (id: number) => post<ShiftDto>(`/shifts/${id}/end`, undefined, { silent: true }),
  setAssignments: (id: number, items: { zone_id?: number; table_id?: number }[]) =>
    put<ShiftAssignment[]>(`/shifts/${id}/assignments`, { items }, { silent: true }),
}
