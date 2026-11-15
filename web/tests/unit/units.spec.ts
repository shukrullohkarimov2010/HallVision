import { describe, expect, it } from 'vitest'
import { durationParts, sameJson, THRESHOLD_META } from '@/lib/units'

describe('durationParts', () => {
  it('uses seconds below two minutes and minutes above', () => {
    expect(durationParts(45)).toEqual({ unit: 'seconds', n: 45 })
    expect(durationParts(300)).toEqual({ unit: 'minutes', n: 5 })
    expect(durationParts(150)).toEqual({ unit: 'minutes', n: 2.5 })
    expect(durationParts(125)).toEqual({ unit: 'seconds', n: 125 })
  })
})

describe('thresholds meta', () => {
  it('keeps every default inside the server range (docs/03 §5)', () => {
    for (const m of THRESHOLD_META) {
      expect(m.def).toBeGreaterThanOrEqual(m.min)
      expect(m.def).toBeLessThanOrEqual(m.max)
    }
    expect(THRESHOLD_META.find((m) => m.key === 'wait_threshold_sec')).toMatchObject({
      min: 60,
      max: 1800,
      def: 300,
    })
  })
  it('compares structurally', () => {
    expect(sameJson({ a: [1, 2] }, { a: [1, 2] })).toBe(true)
    expect(sameJson({ a: 1 }, { a: 2 })).toBe(false)
  })
})
