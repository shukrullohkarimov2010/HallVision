import type { Layout, TableKind } from '@/api/types'

/**
 * Outline of a table in its own coordinate frame (origin at the centre), shared by the floor plan editor
 * and the live hall view so a table looks the same while it is drawn and while it is served (05 §3.3).
 */
export function tablePath(kind: TableKind, w: number, h: number): string {
  const hw = w / 2
  const hh = h / 2
  if (kind === 'bar') {
    // a bar counter segment: a thick arc bulging up
    const t = Math.min(h * 0.55, w / 3)
    return [
      `M ${-hw} ${hh}`,
      `A ${hw} ${h} 0 0 1 ${hw} ${hh}`,
      `L ${hw - t} ${hh}`,
      `A ${Math.max(hw - t, 1)} ${Math.max(h - t, 1)} 0 0 0 ${-hw + t} ${hh}`,
      'Z',
    ].join(' ')
  }
  const r = kind === 'sofa' ? Math.min(w, h) / 2 : Math.min(14, Math.min(w, h) / 4)
  return [
    `M ${-hw + r} ${-hh}`,
    `H ${hw - r}`,
    `A ${r} ${r} 0 0 1 ${hw} ${-hh + r}`,
    `V ${hh - r}`,
    `A ${r} ${r} 0 0 1 ${hw - r} ${hh}`,
    `H ${-hw + r}`,
    `A ${r} ${r} 0 0 1 ${-hw} ${hh - r}`,
    `V ${-hh + r}`,
    `A ${r} ${r} 0 0 1 ${-hw + r} ${-hh}`,
    'Z',
  ].join(' ')
}

/** SVG transform that puts a shape drawn around the origin at the table's position and rotation. */
export function layoutTransform(l: Layout): string {
  return `translate(${l.x + l.w / 2} ${l.y + l.h / 2}) rotate(${l.rotation})`
}

/** Small chair dots around the table (decoration that also tells the seat count at a glance). */
export function seatDots(seats: number, w: number, h: number): { x: number; y: number }[] {
  const n = Math.min(Math.max(seats, 0), 12)
  const dots: { x: number; y: number }[] = []
  const gap = 12
  const perSide = [0, 0] // top, bottom share the load; leftover goes to the sides
  const horiz = Math.max(1, Math.min(Math.floor(w / 28), Math.ceil(n / 2)))
  perSide[0] = Math.min(horiz, Math.ceil(n / 2))
  perSide[1] = Math.min(horiz, n - perSide[0])
  const rest = n - perSide[0] - perSide[1]
  const place = (count: number, y: number) => {
    for (let i = 0; i < count; i++) dots.push({ x: -w / 2 + (w * (i + 1)) / (count + 1), y })
  }
  place(perSide[0], -h / 2 - gap / 2)
  place(perSide[1], h / 2 + gap / 2)
  for (let i = 0; i < rest; i++)
    dots.push({ x: i % 2 === 0 ? -w / 2 - gap / 2 : w / 2 + gap / 2, y: 0 })
  return dots
}
