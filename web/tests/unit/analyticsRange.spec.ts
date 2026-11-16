import { describe, expect, it } from 'vitest'
import {
  allowedGranularities,
  beyondHistory,
  defaultGranularity,
  presetRange,
  rangeDays,
} from '@/lib/analyticsRange'

const TZ = 'Asia/Almaty'
// 2026-11-16 22:00 UTC is already 2026-11-17 in Almaty (UTC+5)
const now = new Date('2026-11-16T22:00:00Z')

describe('analytics range', () => {
  it('presets are calendar days of the venue zone', () => {
    expect(presetRange('today', now, TZ)).toEqual({ from: '2026-11-17', to: '2026-11-17' })
    expect(presetRange('yesterday', now, TZ)).toEqual({ from: '2026-11-16', to: '2026-11-16' })
    expect(presetRange('7d', now, TZ)).toEqual({ from: '2026-11-11', to: '2026-11-17' })
    expect(presetRange('30d', now, TZ)).toEqual({ from: '2026-10-19', to: '2026-11-17' })
  })

  it('counts inclusive days and picks granularity', () => {
    expect(rangeDays({ from: '2026-11-01', to: '2026-11-01' })).toBe(1)
    expect(rangeDays({ from: '2026-11-01', to: '2026-11-30' })).toBe(30)
    expect(defaultGranularity({ from: '2026-11-15', to: '2026-11-17' })).toBe('hour')
    expect(defaultGranularity({ from: '2026-11-01', to: '2026-11-17' })).toBe('day')
    expect(allowedGranularities({ from: '2026-11-11', to: '2026-11-17' })).toEqual(['hour', 'day'])
    expect(allowedGranularities({ from: '2026-10-19', to: '2026-11-17' })).toEqual(['day', 'week'])
  })

  it('detects a range beyond the plan history', () => {
    const r = { from: '2026-09-01', to: '2026-11-17' }
    expect(beyondHistory(r, 30, now, TZ)).toBe(true)
    expect(beyondHistory(r, 180, now, TZ)).toBe(false)
    expect(beyondHistory(r, null, now, TZ)).toBe(false)
  })
})
