import type { Layout, Point } from '@/api/types'

/**
 * Pure geometry for the setup editors (ROI, areas, floor plan).
 * ROI/area points are normalized to the camera frame (0..1); the floor plan lives on a 1000x1000 canvas.
 */

export const GRID = 10
export const PLAN_SIZE = 1000

export function clamp(v: number, min: number, max: number): number {
  return Math.min(max, Math.max(min, v))
}

export function round(v: number, digits = 4): number {
  const k = 10 ** digits
  return Math.round(v * k) / k
}

/** Pixel position inside a box of the given size → normalized 0..1 point (clamped, rounded to 4 digits). */
export function normalizePoint(x: number, y: number, width: number, height: number): Point {
  if (width <= 0 || height <= 0) return [0, 0]
  return [round(clamp(x / width, 0, 1)), round(clamp(y / height, 0, 1))]
}

export function denormalizePoint(p: Point, width: number, height: number): [number, number] {
  return [p[0] * width, p[1] * height]
}

/** Signed area (shoelace). Positive for clockwise polygons in screen coordinates. */
export function polygonArea(points: Point[]): number {
  let sum = 0
  for (let i = 0; i < points.length; i++) {
    const [x1, y1] = points[i]
    const [x2, y2] = points[(i + 1) % points.length]
    sum += x1 * y2 - x2 * y1
  }
  return sum / 2
}

export function centroid(points: Point[]): Point {
  if (!points.length) return [0, 0]
  const n = points.length
  return [points.reduce((s, p) => s + p[0], 0) / n, points.reduce((s, p) => s + p[1], 0) / n]
}

function cross(o: Point, a: Point, b: Point): number {
  return (a[0] - o[0]) * (b[1] - o[1]) - (a[1] - o[1]) * (b[0] - o[0])
}

function onSegment(a: Point, b: Point, p: Point): boolean {
  return (
    Math.min(a[0], b[0]) <= p[0] &&
    p[0] <= Math.max(a[0], b[0]) &&
    Math.min(a[1], b[1]) <= p[1] &&
    p[1] <= Math.max(a[1], b[1])
  )
}

const EPS = 1e-12

/** True when the closed segments a-b and c-d share at least one point (touching counts). */
export function segmentsIntersect(a: Point, b: Point, c: Point, d: Point): boolean {
  const d1 = cross(c, d, a)
  const d2 = cross(c, d, b)
  const d3 = cross(a, b, c)
  const d4 = cross(a, b, d)
  if (
    ((d1 > EPS && d2 < -EPS) || (d1 < -EPS && d2 > EPS)) &&
    ((d3 > EPS && d4 < -EPS) || (d3 < -EPS && d4 > EPS))
  )
    return true
  if (Math.abs(d1) <= EPS && onSegment(c, d, a)) return true
  if (Math.abs(d2) <= EPS && onSegment(c, d, b)) return true
  if (Math.abs(d3) <= EPS && onSegment(a, b, c)) return true
  if (Math.abs(d4) <= EPS && onSegment(a, b, d)) return true
  return false
}

export type PolygonProblem =
  'too_few' | 'out_of_range' | 'duplicate' | 'self_intersect' | 'zero_area'

/** Same rules as the server (`03 §5`): ≥ 3 points in 0..1, distinct, non-degenerate, simple (no self-intersection). */
export function polygonProblem(points: Point[]): PolygonProblem | null {
  if (points.length < 3) return 'too_few'
  if (points.some(([x, y]) => x < 0 || x > 1 || y < 0 || y > 1)) return 'out_of_range'
  for (let i = 0; i < points.length; i++)
    for (let j = i + 1; j < points.length; j++)
      if (points[i][0] === points[j][0] && points[i][1] === points[j][1]) return 'duplicate'
  const n = points.length
  for (let i = 0; i < n; i++) {
    const a = points[i]
    const b = points[(i + 1) % n]
    for (let j = i + 1; j < n; j++) {
      // edges sharing a vertex are adjacent: they may only meet at that vertex
      const adjacent = j === i + 1 || (i === 0 && j === n - 1)
      const c = points[j]
      const d = points[(j + 1) % n]
      if (adjacent) {
        // adjacent edges overlapping along a line (a fold-back) would be collinear and overlapping
        const shared = j === i + 1 ? b : a
        const other1 = shared === b ? a : b
        const other2 = shared === c ? d : c
        if (Math.abs(cross(shared, other1, other2)) <= EPS) {
          const dot =
            (other1[0] - shared[0]) * (other2[0] - shared[0]) +
            (other1[1] - shared[1]) * (other2[1] - shared[1])
          if (dot > 0) return 'self_intersect'
        }
        continue
      }
      if (segmentsIntersect(a, b, c, d)) return 'self_intersect'
    }
  }
  if (Math.abs(polygonArea(points)) < 1e-6) return 'zero_area'
  return null
}

export const isValidPolygon = (points: Point[]): boolean => polygonProblem(points) === null

export function pointInPolygon(p: Point, polygon: Point[]): boolean {
  let inside = false
  for (let i = 0, j = polygon.length - 1; i < polygon.length; j = i++) {
    const [xi, yi] = polygon[i]
    const [xj, yj] = polygon[j]
    if (yi > p[1] !== yj > p[1] && p[0] < ((xj - xi) * (p[1] - yi)) / (yj - yi) + xi)
      inside = !inside
  }
  return inside
}

/** Index of the vertex within `radius` of the point (nearest wins), or -1. */
export function hitVertex(points: Point[], p: Point, radius: number): number {
  let best = -1
  let bestD = radius
  points.forEach((v, i) => {
    const d = Math.hypot(v[0] - p[0], v[1] - p[1])
    if (d <= bestD) {
      best = i
      bestD = d
    }
  })
  return best
}

/** Same polygon (same vertices in the same order). Used for "ROIs must not be equal" and dirty checks. */
export function samePolygon(a: Point[], b: Point[]): boolean {
  return a.length === b.length && a.every((p, i) => p[0] === b[i][0] && p[1] === b[i][1])
}

/** `in_side` of an entrance line (04 decision): "left" is the left of the direction p1 → p2 as seen on screen. */
export function sideOfLine(p1: Point, p2: Point, p: Point): 'left' | 'right' {
  // screen y points down: cross < 0 means the point lies to the left of p1 → p2
  return cross(p1, p2, p) < 0 ? 'left' : 'right'
}

/** Unit normal of p1 → p2 pointing to the given side (screen coordinates), for drawing the "in" arrow. */
export function sideNormal(p1: Point, p2: Point, side: 'left' | 'right'): Point {
  const dx = p2[0] - p1[0]
  const dy = p2[1] - p1[1]
  const len = Math.hypot(dx, dy) || 1
  // left of the direction in screen coordinates is (dy, -dx)
  const [nx, ny] = [dy / len, -dx / len]
  return side === 'left' ? [nx, ny] : [-nx, -ny]
}

/* ------------------------------ floor plan ------------------------------ */

export const snap = (v: number, step = GRID): number => Math.round(v / step) * step

/** Keeps a table inside the canvas (server range: x,y 0..1000, w,h 1..1000) and on the grid. */
export function normalizeLayout(l: Layout, grid = GRID): Layout {
  const w = clamp(snap(l.w, grid) || grid, grid, PLAN_SIZE)
  const h = clamp(snap(l.h, grid) || grid, grid, PLAN_SIZE)
  return {
    x: clamp(snap(l.x, grid), 0, PLAN_SIZE - w),
    y: clamp(snap(l.y, grid), 0, PLAN_SIZE - h),
    w,
    h,
    rotation: ((Math.round(l.rotation) % 360) + 360) % 360,
  }
}

/** A free spot for a new table of the given size: first grid cell (row-major) not overlapping existing ones. */
export function findFreeSpot(
  existing: Layout[],
  w = 80,
  h = 80,
  gap = 20,
): { x: number; y: number } {
  for (let y = gap; y + h <= PLAN_SIZE; y += h + gap)
    for (let x = gap; x + w <= PLAN_SIZE; x += w + gap) {
      const hit = existing.some(
        (l) =>
          x < l.x + l.w + gap / 2 &&
          x + w + gap / 2 > l.x &&
          y < l.y + l.h + gap / 2 &&
          y + h + gap / 2 > l.y,
      )
      if (!hit) return { x, y }
    }
  return { x: gap, y: gap }
}

/** Next table number "T01", "T02", … that is not taken. */
export function nextTableNumber(taken: string[]): string {
  const used = new Set(taken.map((n) => n.toUpperCase()))
  for (let i = 1; i < 1000; i++) {
    const n = `T${String(i).padStart(2, '0')}`
    if (!used.has(n)) return n
  }
  return `T${taken.length + 1}`
}

/* ------------------------------ colour (uniform picker) ------------------------------ */

/** RGB 0..255 → OpenCV HSV (H 0..179, S 0..255, V 0..255), as the edge agent expects. */
export function rgbToCvHsv(r: number, g: number, b: number): [number, number, number] {
  const rn = r / 255
  const gn = g / 255
  const bn = b / 255
  const max = Math.max(rn, gn, bn)
  const min = Math.min(rn, gn, bn)
  const d = max - min
  let h = 0
  if (d !== 0) {
    if (max === rn) h = ((gn - bn) / d) % 6
    else if (max === gn) h = (bn - rn) / d + 2
    else h = (rn - gn) / d + 4
    h *= 60
    if (h < 0) h += 360
  }
  const s = max === 0 ? 0 : d / max
  return [Math.round(h / 2) % 180, Math.round(s * 255), Math.round(max * 255)]
}

export interface HsvBox {
  h: [number, number]
  s: [number, number]
  v: [number, number]
}

/** Range around a picked colour. Hue ±10 (can wrap for reds: h0 > h1), saturation/value tolerant towards darker/less saturated. */
export function hsvRangeAround([h, s, v]: [number, number, number]): HsvBox {
  const lo = (h - 10 + 180) % 180
  const hi = (h + 10) % 180
  return {
    h: [lo, hi],
    s: [clamp(s - 70, 0, 255), 255],
    v: [clamp(v - 80, 0, 255), 255],
  }
}

export function inHsvRange(hsv: [number, number, number], box: HsvBox): boolean {
  const [h, s, v] = hsv
  const [h0, h1] = box.h
  const hueOk = h0 <= h1 ? h >= h0 && h <= h1 : h >= h0 || h <= h1
  return hueOk && s >= box.s[0] && s <= box.s[1] && v >= box.v[0] && v <= box.v[1]
}

/** OpenCV HSV → "rgb(r, g, b)", for swatches. */
export function cvHsvToCss(h: number, s: number, v: number): string {
  const hh = (h * 2) / 60
  const sn = s / 255
  const vn = v / 255
  const c = vn * sn
  const x = c * (1 - Math.abs((hh % 2) - 1))
  const [r1, g1, b1] =
    hh < 1
      ? [c, x, 0]
      : hh < 2
        ? [x, c, 0]
        : hh < 3
          ? [0, c, x]
          : hh < 4
            ? [0, x, c]
            : hh < 5
              ? [x, 0, c]
              : [c, 0, x]
  const m = vn - c
  const to = (n: number) => Math.round((n + m) * 255)
  return `rgb(${to(r1)}, ${to(g1)}, ${to(b1)})`
}
