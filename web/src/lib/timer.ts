import type { Table } from '@/api/types'

export interface TimerView {
  type: 'wait' | 'stay' | 'cleaning'
  /** seconds since the timer started (server time) */
  elapsed: number
  threshold: number
  /** elapsed / threshold, may exceed 1 */
  ratio: number
  /** elapsed passed the threshold */
  over: boolean
  /** seconds left to the threshold, 0 when over */
  remaining: number
}

/**
 * Timer of a table at `nowMs` (server time). `seated` carries a `wait` timer counting towards the
 * threshold ("ждёт 02:41" of 05:00); `waiting` is the same timer past the threshold.
 */
export function timerView(table: Pick<Table, 'timer'>, nowMs: number): TimerView | null {
  const t = table.timer
  if (!t) return null
  const started = Date.parse(t.started_at)
  const elapsed = Number.isFinite(started)
    ? Math.max(0, Math.floor((nowMs - started) / 1000))
    : Math.max(0, t.elapsed_sec)
  const threshold = t.threshold_sec > 0 ? t.threshold_sec : 0
  return {
    type: t.type,
    elapsed,
    threshold,
    ratio: threshold ? elapsed / threshold : 0,
    over: threshold > 0 && elapsed >= threshold,
    remaining: Math.max(0, threshold - elapsed),
  }
}
