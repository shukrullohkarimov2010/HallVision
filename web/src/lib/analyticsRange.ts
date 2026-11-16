import type { Granularity } from '@/api/analytics'
import { addDays, intlLocale, localDateISO } from '@/lib/time'

/** Quick ranges of the analytics toolbar (05 section 3.4). All dates are calendar days of the venue time zone. */
export type RangePreset = 'today' | 'yesterday' | '7d' | '30d' | 'custom'
export const RANGE_PRESETS: RangePreset[] = ['today', 'yesterday', '7d', '30d', 'custom']

export interface DateRange {
  from: string
  to: string
}

export function presetRange(
  preset: Exclude<RangePreset, 'custom'>,
  now: Date,
  tz: string,
): DateRange {
  const today = localDateISO(now, tz)
  switch (preset) {
    case 'today':
      return { from: today, to: today }
    case 'yesterday': {
      const y = addDays(today, -1)
      return { from: y, to: y }
    }
    case '7d':
      return { from: addDays(today, -6), to: today }
    case '30d':
      return { from: addDays(today, -29), to: today }
  }
}

/** Number of calendar days in an inclusive range. */
export function rangeDays(r: DateRange): number {
  const [y1, m1, d1] = r.from.split('-').map(Number)
  const [y2, m2, d2] = r.to.split('-').map(Number)
  return Math.round((Date.UTC(y2, m2 - 1, d2) - Date.UTC(y1, m1 - 1, d1)) / 86_400_000) + 1
}

/** The server default: hours up to three days, days beyond. Weekly only makes sense from two weeks on. */
export function defaultGranularity(r: DateRange): Granularity {
  return rangeDays(r) <= 3 ? 'hour' : 'day'
}
export function allowedGranularities(r: DateRange): Granularity[] {
  const d = rangeDays(r)
  return d <= 7 ? ['hour', 'day'] : ['day', 'week']
}

/** Earliest allowed `from` for a plan that keeps `historyDays` days (the server answers 402 beyond it). */
export function earliestFrom(
  historyDays: number | null,
  now: Date,
  tz: string,
): string | undefined {
  return historyDays ? addDays(localDateISO(now, tz), -historyDays) : undefined
}

/** True when the range reaches back further than the plan keeps data. */
export function beyondHistory(
  r: DateRange,
  historyDays: number | null,
  now: Date,
  tz: string,
): boolean {
  const earliest = earliestFrom(historyDays, now, tz)
  return !!earliest && r.from < earliest
}

/** Axis label of a bucket (a UTC instant) in the venue zone: "14:00" for hours, "15 нояб." for days. */
export function bucketLabel(iso: string, g: Granularity, tz: string, locale: string): string {
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return iso
  const base = { timeZone: tz }
  if (g === 'hour') {
    return new Intl.DateTimeFormat(intlLocale(locale), {
      ...base,
      hour: '2-digit',
      minute: '2-digit',
      hourCycle: 'h23',
    }).format(d)
  }
  return new Intl.DateTimeFormat(intlLocale(locale), {
    ...base,
    day: 'numeric',
    month: 'short',
  }).format(d)
}

/** For multi-day hourly charts: "15.11 14:00". */
export function bucketLabelLong(iso: string, tz: string, locale: string): string {
  const d = new Date(iso)
  return new Intl.DateTimeFormat(intlLocale(locale), {
    timeZone: tz,
    day: '2-digit',
    month: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  }).format(d)
}

/** Weekday names Monday first, from Intl (no dictionary needed). */
export function weekdayNames(locale: string): string[] {
  const f = new Intl.DateTimeFormat(intlLocale(locale), { weekday: 'short', timeZone: 'UTC' })
  // 2024-01-01 is a Monday
  return Array.from({ length: 7 }, (_, i) => f.format(new Date(Date.UTC(2024, 0, 1 + i))))
}

/** Hour (0..23) of an instant in the zone, and the weekday (1 = Monday) - used to pick the "typical day" profile. */
export function isoWeekday(date: Date, tz: string): number {
  const name = new Intl.DateTimeFormat('en-US', { timeZone: tz, weekday: 'short' }).format(date)
  return ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'].indexOf(name) + 1
}

/** Axis label for a chart over `days` days: hours of several days carry the date. */
export function axisLabel(
  iso: string,
  g: Granularity,
  days: number,
  tz: string,
  locale: string,
): string {
  return g === 'hour' && days > 1
    ? bucketLabelLong(iso, tz, locale)
    : bucketLabel(iso, g, tz, locale)
}
