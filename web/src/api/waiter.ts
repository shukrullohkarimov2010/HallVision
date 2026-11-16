import { get, http, post } from './http'
import type { AckAction, AppNotification, Paginated } from './types'

export interface AckResult {
  id: string
  acknowledged_at: string
  ack_action: AckAction
  response_seconds: number | null
}

export const notificationsApi = {
  list: async (params: { unread?: boolean; page?: number; per_page?: number } = {}) => {
    const res = await http.get<Paginated<AppNotification>>('/notifications', {
      params: {
        unread: params.unread ? 1 : undefined,
        page: params.page,
        per_page: params.per_page,
      },
      silent: true,
    })
    return res.data
  },
  ack: (id: string, action: AckAction) =>
    post<AckResult>(`/notifications/${id}/ack`, { action }, { silent: true }),
}

/** Personal KPIs of a period (`analytics.personal`, plan feature `waiter_kpi`). */
export interface WaiterKpiRow {
  user: { id: number; name: string | null }
  alerts_received: number
  alerts_accepted: number
  response_avg_sec: number | null
  response_p90_sec: number | null
  sessions_served: number
  false_alarms: number
}
export const waiterKpiApi = {
  mine: (venueId: number, from: string, to: string) =>
    get<{ waiters: WaiterKpiRow[] }>('/analytics/waiters', {
      params: { venue_id: venueId, from, to },
      silent: true,
    }),
}
