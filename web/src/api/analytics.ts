import { get, http } from './http'
import type { Paginated, Session } from './types'

/** Query of every analytics endpoint (03 §8): venue-local dates, optional granularity and zone. */
export interface AnalyticsParams {
  venue_id: number
  from: string
  to: string
  granularity?: Granularity
  zone_id?: number
}
export type Granularity = 'hour' | 'day' | 'week'

export interface OccupancyPoint {
  bucket: string
  occupancy: number | null
  occupied_tables: number | null
  guests_present_max: number | null
}
export interface Occupancy {
  series: OccupancyPoint[]
  peak: { bucket: string; occupancy: number } | null
  avg_occupancy: number | null
}
export interface HourlyProfile {
  matrix: { dow: number; hour: number; occupancy: number | null }[]
}
export interface Waiting {
  avg_sec: number | null
  p50_sec: number | null
  p90_sec: number | null
  exceeded_share: number | null
  exceeded_count: number
  series: {
    bucket: string
    avg_sec: number | null
    p90_sec: number | null
    exceeded_count: number
    sessions: number
  }[]
  reaction: { avg_sec: number | null; p90_sec: number | null }
}
export interface Turnover {
  sessions: number
  avg_stay_sec: number | null
  avg_cleaning_sec: number | null
  avg_idle_sec: number | null
  turns_per_table: number
  by_table: {
    table_id: number
    number: string | null
    sessions: number
    avg_stay_sec: number | null
  }[]
}
export interface Flow {
  in_total: number
  series: {
    bucket: string
    in: number
    out: number | null
    present_max: number | null
    queue_max: number | null
  }[]
  queue: { avg_len: number; max_len: number; avg_wait_min: number } | null
}
export interface WaiterRow {
  user: { id: number; name: string | null }
  alerts_received: number
  alerts_accepted: number
  response_avg_sec: number | null
  response_p90_sec: number | null
  sessions_served: number
  false_alarms: number
}
export interface Forecast {
  tables: {
    table_id: number
    number: string
    status: string
    predicted_free_at: string | null
    minutes_left: number | null
    method: string | null
  }[]
  next_free: { table_id: number; predicted_free_at: string } | null
  flow_next_hours:
    { hour: string; expected_occupancy: number | null; expected_guests_in: number | null }[] | null
}

export type ExportType = 'occupancy' | 'waiting' | 'turnover' | 'events' | 'sessions'
export const EXPORT_TYPES: ExportType[] = ['occupancy', 'waiting', 'turnover', 'events', 'sessions']

/** A 402 (period beyond the plan history) is shown inline by the section, not as the global plan modal. */
const q = (p: Partial<AnalyticsParams>) => ({ params: p, silent: true, noPlanModal: true })

export const analyticsApi = {
  occupancy: (p: AnalyticsParams) => get<Occupancy>('/analytics/occupancy', q(p)),
  hourlyProfile: (p: AnalyticsParams) => get<HourlyProfile>('/analytics/hourly-profile', q(p)),
  waiting: (p: AnalyticsParams) => get<Waiting>('/analytics/waiting', q(p)),
  turnover: (p: AnalyticsParams) => get<Turnover>('/analytics/turnover', q(p)),
  flow: (p: AnalyticsParams) => get<Flow>('/analytics/flow', q(p)),
  waiters: (p: AnalyticsParams) => get<{ waiters: WaiterRow[] }>('/analytics/waiters', q(p)),
  forecast: (p: Pick<AnalyticsParams, 'venue_id'> & Partial<AnalyticsParams>) =>
    get<Forecast>('/analytics/forecast', q(p)),
  /** Sessions of a period (`GET /venues/{id}/sessions`), used for the per-table waiting top. */
  sessions: async (venueId: number, from: string, to: string, maxPages = 5): Promise<Session[]> => {
    const out: Session[] = []
    for (let page = 1; page <= maxPages; page++) {
      const res = await http.get<Paginated<Session>>(`/venues/${venueId}/sessions`, {
        params: { from, to, page, per_page: 100 },
        silent: true,
        noPlanModal: true,
      })
      out.push(...res.data.data)
      if (page >= (res.data.meta?.last_page ?? 1)) break
    }
    return out
  },
  /** CSV / XLSX download. Returns the file and the name the server suggests. */
  async export(p: {
    venue_id: number
    type: ExportType
    format: 'csv' | 'xlsx'
    from: string
    to: string
  }): Promise<{ blob: Blob; filename: string }> {
    const res = await http.get<Blob>('/analytics/export', {
      params: p,
      responseType: 'blob',
      silent: true,
    })
    const cd = String(res.headers['content-disposition'] ?? '')
    const m = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(cd)
    return {
      blob: res.data,
      filename: m ? decodeURIComponent(m[1]) : `${p.type}_${p.from}_${p.to}.${p.format}`,
    }
  },
}
