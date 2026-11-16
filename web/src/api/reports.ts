import { get, http, post } from './http'
import type { Paginated } from './types'

export type ReportPeriod = 'daily' | 'weekly'

/** `AiReportResource` (docs/03 §8, docs/06 §7). `structured` is the LLM/template output split into three lists. */
export interface AiReport {
  id: number
  venue_id: number
  period_type: ReportPeriod
  /** venue-local dates `YYYY-MM-DD` */
  period_start: string
  period_end: string
  language: string
  text: string
  structured: {
    highlights?: string[]
    problems?: string[]
    recommendations?: string[]
  } | null
  /** null = deterministic template report (no LLM key on the server) */
  model: string | null
  created_at: string
}

export const reportsApi = {
  list: async (venueId: number, periodType: ReportPeriod, page = 1) =>
    (
      await http.get<Paginated<AiReport>>('/ai-reports', {
        params: { venue_id: venueId, period_type: periodType, page, per_page: 30 },
      })
    ).data,
  show: (id: number) => get<AiReport>(`/ai-reports/${id}`),
  /** 201 new report, 200 replaced; 429 `rate_limited` after 5 manual generations in 24 h. */
  generate: (venueId: number, periodType: ReportPeriod, periodStart: string) =>
    post<AiReport>(
      '/ai-reports/generate',
      { venue_id: venueId, period_type: periodType, period_start: periodStart },
      { silent: true },
    ),
}
