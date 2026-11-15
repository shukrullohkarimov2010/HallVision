import { describe, expect, it } from 'vitest'
import type { Point } from '@/api/types'
import {
  centroid,
  cvHsvToCss,
  findFreeSpot,
  hitVertex,
  hsvRangeAround,
  inHsvRange,
  nextTableNumber,
  normalizeLayout,
  normalizePoint,
  pointInPolygon,
  polygonArea,
  polygonProblem,
  rgbToCvHsv,
  samePolygon,
  segmentsIntersect,
  sideNormal,
  sideOfLine,
  snap,
} from '@/lib/geometry'

const square: Point[] = [
  [0.1, 0.1],
  [0.5, 0.1],
  [0.5, 0.5],
  [0.1, 0.5],
]

describe('ROI polygon validation (03 §5)', () => {
  it('accepts a simple polygon, convex or concave', () => {
    expect(polygonProblem(square)).toBeNull()
    expect(
      polygonProblem([
        [0.1, 0.1],
        [0.6, 0.1],
        [0.6, 0.6],
        [0.35, 0.3],
        [0.1, 0.6],
      ]),
    ).toBeNull()
  })

  it('needs at least 3 points', () => {
    expect(polygonProblem([])).toBe('too_few')
    expect(
      polygonProblem([
        [0.1, 0.1],
        [0.4, 0.4],
      ]),
    ).toBe('too_few')
  })

  it('rejects the bow-tie (self-intersection)', () => {
    expect(
      polygonProblem([
        [0.1, 0.1],
        [0.5, 0.5],
        [0.5, 0.1],
        [0.1, 0.5],
      ]),
    ).toBe('self_intersect')
  })

  it('rejects a vertex touching a non-adjacent edge', () => {
    expect(
      polygonProblem([
        [0.1, 0.1],
        [0.5, 0.1],
        [0.5, 0.5],
        [0.3, 0.1],
        [0.1, 0.5],
      ]),
    ).toBe('self_intersect')
  })

  it('rejects duplicates, collinear (zero area) and out-of-range points', () => {
    expect(
      polygonProblem([
        [0.1, 0.1],
        [0.3, 0.3],
        [0.1, 0.1],
      ]),
    ).toBe('duplicate')
    expect(
      polygonProblem([
        [0.1, 0.1],
        [0.3, 0.3],
        [0.5, 0.5],
      ]),
    ).not.toBeNull()
    expect(
      polygonProblem([
        [0.1, 0.1],
        [1.2, 0.1],
        [0.5, 0.5],
      ]),
    ).toBe('out_of_range')
  })

  it('rejects a fold-back along the same line', () => {
    expect(
      polygonProblem([
        [0.1, 0.1],
        [0.5, 0.1],
        [0.3, 0.1],
        [0.3, 0.5],
      ]),
    ).toBe('self_intersect')
  })
})

describe('coordinates', () => {
  it('normalizes pixel positions to 0..1 and clamps', () => {
    expect(normalizePoint(320, 180, 640, 360)).toEqual([0.5, 0.5])
    expect(normalizePoint(-10, 400, 640, 360)).toEqual([0, 1])
    expect(normalizePoint(213, 120, 640, 360)).toEqual([0.3328, 0.3333])
    expect(normalizePoint(1, 1, 0, 0)).toEqual([0, 0])
  })

  it('computes area, centroid and containment', () => {
    expect(Math.abs(polygonArea(square))).toBeCloseTo(0.16)
    expect(centroid(square)[0]).toBeCloseTo(0.3)
    expect(centroid(square)[1]).toBeCloseTo(0.3)
    expect(pointInPolygon([0.3, 0.3], square)).toBe(true)
    expect(pointInPolygon([0.7, 0.3], square)).toBe(false)
  })

  it('finds the nearest vertex within the radius', () => {
    expect(hitVertex(square, [0.51, 0.49], 0.03)).toBe(2)
    expect(hitVertex(square, [0.9, 0.9], 0.03)).toBe(-1)
  })

  it('compares polygons and intersects segments', () => {
    expect(
      samePolygon(
        square,
        square.map((p) => [...p] as Point),
      ),
    ).toBe(true)
    expect(samePolygon(square, square.slice(1))).toBe(false)
    expect(segmentsIntersect([0, 0], [1, 1], [0, 1], [1, 0])).toBe(true)
    expect(segmentsIntersect([0, 0], [1, 0], [0, 1], [1, 1])).toBe(false)
  })
})

describe('entrance line side (edge decision T31)', () => {
  it('"left" is the left of p1 → p2 on screen (y down)', () => {
    // moving right along the line, the screen-left side is up (smaller y)
    expect(sideOfLine([0.2, 0.5], [0.8, 0.5], [0.5, 0.3])).toBe('left')
    expect(sideOfLine([0.2, 0.5], [0.8, 0.5], [0.5, 0.7])).toBe('right')
  })
  it('the arrow normal points to the chosen side', () => {
    const [nx, ny] = sideNormal([0.2, 0.5], [0.8, 0.5], 'left')
    expect(nx).toBeCloseTo(0)
    expect(ny).toBeCloseTo(-1)
    expect(sideNormal([0.2, 0.5], [0.8, 0.5], 'right')[1]).toBeCloseTo(1)
  })
})

describe('floor plan helpers', () => {
  it('snaps to the 10-unit grid', () => {
    expect(snap(14)).toBe(10)
    expect(snap(15)).toBe(20)
  })

  it('keeps layouts inside the 1000x1000 canvas, on the grid, with rotation 0..359', () => {
    expect(normalizeLayout({ x: 990, y: -20, w: 83, h: 80, rotation: 370 })).toEqual({
      x: 920,
      y: 0,
      w: 80,
      h: 80,
      rotation: 10,
    })
    expect(normalizeLayout({ x: 5, y: 5, w: 0, h: 2000, rotation: -90 })).toMatchObject({
      w: 10,
      h: 1000,
      y: 0,
      rotation: 270,
    })
  })

  it('places a new table in a free cell and numbers it', () => {
    const first = findFreeSpot([])
    const second = findFreeSpot([{ ...first, w: 80, h: 80, rotation: 0 }])
    expect(second).not.toEqual(first)
    expect(nextTableNumber(['T01', 'T03'])).toBe('T02')
    expect(nextTableNumber([])).toBe('T01')
  })
})

describe('uniform colour', () => {
  it('converts RGB to OpenCV HSV', () => {
    expect(rgbToCvHsv(255, 0, 0)).toEqual([0, 255, 255])
    expect(rgbToCvHsv(0, 255, 0)).toEqual([60, 255, 255])
    expect(rgbToCvHsv(0, 0, 255)).toEqual([120, 255, 255])
    expect(rgbToCvHsv(255, 255, 255)).toEqual([0, 0, 255])
  })

  it('builds a range around the pick and matches inside it, with hue wrap for reds', () => {
    const blue = rgbToCvHsv(20, 60, 200)
    const box = hsvRangeAround(blue)
    expect(inHsvRange(blue, box)).toBe(true)
    expect(inHsvRange(rgbToCvHsv(200, 40, 20), box)).toBe(false)
    const red = hsvRangeAround(rgbToCvHsv(220, 20, 20))
    expect(red.h[0]).toBeGreaterThan(red.h[1]) // wraps around 0/179
    expect(inHsvRange(rgbToCvHsv(230, 30, 30), red)).toBe(true)
  })

  it('renders a swatch colour', () => {
    expect(cvHsvToCss(0, 255, 255)).toBe('rgb(255, 0, 0)')
    expect(cvHsvToCss(120, 255, 255)).toBe('rgb(0, 0, 255)')
  })
})
