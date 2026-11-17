import type { TableStatus } from '@/api/types'

/** Fixed by docs/06-business-logic.md §1. */
export const STATUS_COLOR: Record<TableStatus, string> = {
  free: '#22C55E',
  seated: '#3B82F6',
  waiting: '#EF4444',
  serving: '#B91C1C',
  cleaning: '#F59E0B',
  reserved: '#9CA3AF',
  unknown: '#475569',
}
export const SOON_FREE_COLOR = '#A855F7'

/** Text colour on top of the status fill (AA contrast on each fill). */
export const STATUS_INK: Record<TableStatus, string> = {
  free: '#052e16',
  seated: '#ffffff',
  waiting: '#ffffff',
  serving: '#ffffff',
  cleaning: '#422006',
  reserved: '#111827',
  unknown: '#ffffff',
}

/** Icon per status so status is never conveyed by colour alone (05 §8). */
export const STATUS_ICON: Record<TableStatus, string> = {
  free: 'check',
  seated: 'users',
  waiting: 'hand',
  serving: 'utensils',
  cleaning: 'broom',
  reserved: 'lock',
  unknown: 'question',
}

/** List-view priority (05 §3.3): waiting, cleaning, seated, serving, free, then the rest. */
export const STATUS_PRIORITY: Record<TableStatus, number> = {
  waiting: 0,
  cleaning: 1,
  seated: 2,
  serving: 3,
  free: 4,
  reserved: 5,
  unknown: 6,
}

/**
 * The calm treatment of a status: a light tint of its colour with a ring in the full colour. Only a table that
 * is waiting for a waiter gets the saturated solid, so the one thing that needs action is the loudest thing.
 */
export function statusTint(status: TableStatus): string {
  return `color-mix(in srgb, ${STATUS_COLOR[status]} 17%, var(--surface))`
}
export function statusSolid(status: TableStatus): boolean {
  return status === 'waiting'
}
