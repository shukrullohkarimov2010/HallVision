/** Human duration for settings: seconds below two minutes, minutes (with a half step) above. */
export function durationParts(sec: number): { unit: 'seconds' | 'minutes'; n: number } {
  if (sec < 120 || sec % 30 !== 0) return { unit: 'seconds', n: Math.round(sec) }
  const m = sec / 60
  return { unit: 'minutes', n: Number.isInteger(m) ? m : Math.round(m * 10) / 10 }
}

/** Shallow structural equality for plain JSON values (settings forms). */
export function sameJson(a: unknown, b: unknown): boolean {
  return JSON.stringify(a) === JSON.stringify(b)
}

export function clone<T>(v: T): T {
  return JSON.parse(JSON.stringify(v)) as T
}

/** Fixed ranges and defaults of docs/03-api.md section 5 and docs/06-business-logic.md. */
export const THRESHOLD_META = [
  { key: 'seat_confirm_sec', min: 5, max: 120, step: 5, def: 20 },
  { key: 'leave_confirm_sec', min: 15, max: 600, step: 15, def: 60 },
  { key: 'free_confirm_sec', min: 5, max: 300, step: 5, def: 30 },
  { key: 'serve_confirm_sec', min: 1, max: 30, step: 1, def: 3 },
  { key: 'wait_threshold_sec', min: 60, max: 1800, step: 30, def: 300 },
  { key: 'cleaning_sla_sec', min: 60, max: 3600, step: 30, def: 600 },
  { key: 'long_stay_sec', min: 1800, max: 28800, step: 300, def: 5400 },
  { key: 'unknown_after_sec', min: 15, max: 300, step: 5, def: 45 },
  { key: 'manual_hold_sec', min: 30, max: 900, step: 30, def: 120 },
] as const
export type ThresholdKey = (typeof THRESHOLD_META)[number]['key']
