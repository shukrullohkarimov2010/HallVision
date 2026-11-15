/** Time helpers. The API speaks UTC ISO-8601; everything shown to people is in the venue time zone. */

const INTL_LOCALE: Record<string, string> = { ru: 'ru-RU', tg: 'tg-TJ', en: 'en-GB' }

export function intlLocale(locale: string): string {
  return INTL_LOCALE[locale] ?? locale
}

function safeTz(tz: string | null | undefined): string | undefined {
  if (!tz) return undefined
  try {
    new Intl.DateTimeFormat('en', { timeZone: tz })
    return tz
  } catch {
    return undefined
  }
}

function fmt(locale: string, opts: Intl.DateTimeFormatOptions): Intl.DateTimeFormat {
  try {
    return new Intl.DateTimeFormat(intlLocale(locale), opts)
  } catch {
    return new Intl.DateTimeFormat('ru-RU', opts)
  }
}

/** "14:03" in the venue zone. */
export function formatTime(
  iso: string | null | undefined,
  tz: string,
  locale = 'ru',
  seconds = false,
): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return '—'
  return fmt(locale, {
    timeZone: safeTz(tz),
    hour: '2-digit',
    minute: '2-digit',
    second: seconds ? '2-digit' : undefined,
    hourCycle: 'h23',
  }).format(d)
}

/** "15.11.2026, 14:03" in the venue zone. */
export function formatDateTime(iso: string | null | undefined, tz: string, locale = 'ru'): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return '—'
  return fmt(locale, {
    timeZone: safeTz(tz),
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
    hourCycle: 'h23',
  }).format(d)
}

export function formatDate(iso: string | null | undefined, tz: string, locale = 'ru'): string {
  if (!iso) return '—'
  const d = new Date(iso)
  if (Number.isNaN(d.getTime())) return '—'
  return fmt(locale, {
    timeZone: safeTz(tz),
    day: '2-digit',
    month: 'short',
    year: 'numeric',
  }).format(d)
}

/** Local calendar date (YYYY-MM-DD) of an instant in the zone — used for analytics `from`/`to`. */
export function localDateISO(date: Date, tz: string): string {
  const parts = new Intl.DateTimeFormat('en-CA', {
    timeZone: safeTz(tz),
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
  }).formatToParts(date)
  const get = (t: string) => parts.find((p) => p.type === t)?.value ?? '00'
  return `${get('year')}-${get('month')}-${get('day')}`
}

/** Hour of day (0..23) of an instant in the zone. */
export function localHour(date: Date, tz: string): number {
  const h = new Intl.DateTimeFormat('en-GB', {
    timeZone: safeTz(tz),
    hour: '2-digit',
    hourCycle: 'h23',
  }).format(date)
  return Number(h) % 24
}

/** Seconds → "mm:ss" (or "h:mm:ss" past an hour). Negative values clamp to 0. */
export function formatDuration(totalSec: number): string {
  const s = Math.max(0, Math.floor(totalSec))
  const h = Math.floor(s / 3600)
  const m = Math.floor((s % 3600) / 60)
  const sec = s % 60
  const mm = String(m).padStart(2, '0')
  const ss = String(sec).padStart(2, '0')
  return h > 0 ? `${h}:${mm}:${ss}` : `${mm}:${ss}`
}

/** Seconds → whole minutes, rounded half up ("4 мин"). */
export function minutes(sec: number | null | undefined): number {
  return sec == null ? 0 : Math.round(sec / 60)
}

/** Browser's IANA zone, defaulting to the product default. */
export function detectTimezone(): string {
  try {
    return Intl.DateTimeFormat().resolvedOptions().timeZone || 'Asia/Almaty'
  } catch {
    return 'Asia/Almaty'
  }
}

/** Shift a YYYY-MM-DD string by n days. */
export function addDays(isoDate: string, n: number): string {
  const [y, m, d] = isoDate.split('-').map(Number)
  const dt = new Date(Date.UTC(y, m - 1, d + n))
  return dt.toISOString().slice(0, 10)
}

export const TIMEZONES = [
  'Asia/Almaty',
  'Asia/Dushanbe',
  'Asia/Tashkent',
  'Asia/Bishkek',
  'Asia/Aqtobe',
  'Asia/Qyzylorda',
  'Europe/Moscow',
  'Asia/Dubai',
  'Europe/Istanbul',
  'Europe/London',
  'UTC',
]

/** Offset (ms) of a zone from UTC at the given instant. */
function zoneOffsetMs(at: Date, tz: string): number {
  const parts = new Intl.DateTimeFormat('en-US', {
    timeZone: safeTz(tz),
    hourCycle: 'h23',
    year: 'numeric',
    month: '2-digit',
    day: '2-digit',
    hour: '2-digit',
    minute: '2-digit',
    second: '2-digit',
  }).formatToParts(at)
  const get = (t: string) => Number(parts.find((p) => p.type === t)?.value ?? 0)
  const asUtc = Date.UTC(
    get('year'),
    get('month') - 1,
    get('day'),
    get('hour'),
    get('minute'),
    get('second'),
  )
  return asUtc - Math.floor(at.getTime() / 1000) * 1000
}

/** The UTC instant at which the local calendar day `YYYY-MM-DD` starts in the zone. */
export function startOfLocalDay(isoDate: string, tz: string): Date {
  const [y, m, d] = isoDate.split('-').map(Number)
  const guess = Date.UTC(y, m - 1, d)
  let t = guess - zoneOffsetMs(new Date(guess), tz)
  t = guess - zoneOffsetMs(new Date(t), tz) // second pass settles DST edges
  return new Date(t)
}

/** The last millisecond of the local calendar day in the zone, as a UTC instant. */
export function endOfLocalDay(isoDate: string, tz: string): Date {
  return new Date(startOfLocalDay(addDays(isoDate, 1), tz).getTime() - 1)
}
