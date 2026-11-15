import type { PlanFeature, PlanLimits } from '@/api/types'

/** Mirror of backend PlanSeeder (docs/02-database.md §2). Used only for display when the API doesn't send limits. */
export const PLAN_LIMITS: Record<string, PlanLimits> = {
  starter: {
    max_venues: 1,
    max_cameras: 4,
    max_tables: 30,
    history_days: 30,
    ai_reports: false,
    api_access: false,
    clips: true,
    forecast: true,
    waiter_kpi: false,
  },
  pro: {
    max_venues: 5,
    max_cameras: 20,
    max_tables: 150,
    history_days: 180,
    ai_reports: true,
    api_access: false,
    clips: true,
    forecast: true,
    waiter_kpi: true,
  },
  network: {
    max_venues: null,
    max_cameras: null,
    max_tables: null,
    history_days: 366,
    ai_reports: true,
    api_access: true,
    clips: true,
    forecast: true,
    waiter_kpi: true,
  },
}
export const PLAN_ORDER = ['starter', 'pro', 'network'] as const

/** Trial organizations get `pro` limits (06 §8). */
export function effectivePlan(code: string | null | undefined, status?: string): string {
  if (status === 'trial') return 'pro'
  return code && PLAN_LIMITS[code] ? code : 'starter'
}

export function hasFeature(limits: PlanLimits | null | undefined, feature: PlanFeature): boolean {
  return Boolean(limits?.[feature])
}
