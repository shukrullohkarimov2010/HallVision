import { describe, expect, it } from 'vitest'
import {
  addDays,
  endOfLocalDay,
  startOfLocalDay,
  formatDateTime,
  formatDuration,
  formatTime,
  localDateISO,
  localHour,
} from '@/lib/time'

describe('time formatting in the venue time zone', () => {
  // 2026-11-15T14:03:22Z is 19:03 in Asia/Almaty (UTC+5) and 14:03 in UTC
  const iso = '2026-11-15T14:03:22Z'

  it('formats UTC instants in the venue zone', () => {
    expect(formatTime(iso, 'Asia/Almaty')).toBe('19:03')
    expect(formatTime(iso, 'UTC')).toBe('14:03')
    expect(formatTime(iso, 'Asia/Almaty', 'ru', true)).toBe('19:03:22')
  })

  it('moves the calendar date across midnight', () => {
    expect(localDateISO(new Date('2026-11-15T20:30:00Z'), 'Asia/Almaty')).toBe('2026-11-16')
    expect(localDateISO(new Date('2026-11-15T20:30:00Z'), 'UTC')).toBe('2026-11-15')
    expect(localHour(new Date('2026-11-15T20:30:00Z'), 'Asia/Almaty')).toBe(1)
  })

  it('returns a dash for missing or invalid input', () => {
    expect(formatTime(null, 'UTC')).toBe('—')
    expect(formatDateTime('garbage', 'UTC')).toBe('—')
  })

  it('formats timers as mm:ss and h:mm:ss', () => {
    expect(formatDuration(161)).toBe('02:41')
    expect(formatDuration(3725)).toBe('1:02:05')
    expect(formatDuration(-4)).toBe('00:00')
  })

  it('shifts dates by whole days', () => {
    expect(addDays('2026-11-30', 1)).toBe('2026-12-01')
    expect(addDays('2026-03-01', -1)).toBe('2026-02-28')
  })

  it('finds the UTC bounds of a local day (event filters)', () => {
    // Asia/Almaty is UTC+5: the local day 2026-11-16 starts at 2026-11-15T19:00:00Z
    expect(startOfLocalDay('2026-11-16', 'Asia/Almaty').toISOString()).toBe(
      '2026-11-15T19:00:00.000Z',
    )
    expect(endOfLocalDay('2026-11-16', 'Asia/Almaty').toISOString()).toBe(
      '2026-11-16T18:59:59.999Z',
    )
    expect(startOfLocalDay('2026-11-16', 'UTC').toISOString()).toBe('2026-11-16T00:00:00.000Z')
    // New York in summer is UTC-4 (DST)
    expect(startOfLocalDay('2026-07-01', 'America/New_York').toISOString()).toBe(
      '2026-07-01T04:00:00.000Z',
    )
  })
})
