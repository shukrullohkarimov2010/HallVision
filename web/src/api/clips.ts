import { del, get, getAll, http } from './http'
import type { Clip, HallEvent, Paginated } from './types'

export const clipsApi = {
  list: (venueId: number, params: Record<string, unknown> = {}) =>
    getAll<Clip>(`/venues/${venueId}/clips`, params),
  /** Pre-signed URL (valid 5 min); the backend writes `clip_access_logs` on every call. */
  show: (id: number) => get<{ url: string; expires_in: number }>(`/clips/${id}`, { silent: true }),
  remove: (id: number) => del(`/clips/${id}`, { silent: true }),
}

export const eventsApi = {
  list: async (venueId: number, params: Record<string, unknown>) => {
    const res = await http.get<Paginated<HallEvent>>(`/venues/${venueId}/events`, {
      params,
      paramsSerializer: { indexes: false },
    })
    return res.data
  },
}
