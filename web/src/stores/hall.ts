import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import type {
  AppNotification,
  HallState,
  HallSummary,
  NextFree,
  Table,
  TableStatus,
} from '@/api/types'
import { TABLE_STATUSES } from '@/api/types'
import { STATUS_PRIORITY } from '@/lib/status'

export type Connection = 'live' | 'polling' | 'offline'

/** `TableUpdated` payload (03 §11). */
export interface TableUpdatedPayload {
  table: Table
  event: { type: string; id: number } | null
}
export interface SummaryPayload {
  summary: Partial<HallSummary>
  next_free: NextFree | null
}

/**
 * Live state of one venue's hall (05 §5). Realtime events patch single tables (`TableUpdated`) and the
 * summary (`HallSummaryUpdated`); a full `hall-state` load (first paint, reconnect, polling) replaces it.
 * Local timers run against server time: `offset = server_time - Date.now()` (05 §4).
 */
export const useHallStore = defineStore('hall', () => {
  const venueId = ref<number | null>(null)
  const tables = ref<Record<number, Table>>({})
  const summary = ref<Partial<HallSummary>>({})
  const queue = ref<HallState['queue']>(null)
  const nextFree = ref<NextFree | null>(null)
  const devices = ref<HallState['devices']>({ online: 0, offline: 0 })
  const alerts = ref<AppNotification[]>([])
  const connection = ref<Connection>('polling')
  /** True when a realtime transport exists; without it, polling is the normal mode, not a fault. */
  const realtimeAvailable = ref(false)
  const loaded = ref(false)
  const loading = ref(false)
  const error = ref(false)
  const offsetMs = ref(0)
  const lastSyncAt = ref<number | null>(null)

  const list = computed(() => Object.values(tables.value).sort(byNumber))
  const active = computed(() => list.value.filter((t) => t.is_active !== false))
  /** Counts per status: from the visible tables, so the bar never contradicts the plan; the server summary is the fallback. */
  const counts = computed<HallSummary>(() => {
    const out = Object.fromEntries(TABLE_STATUSES.map((s) => [s, 0])) as HallSummary
    if (active.value.length) for (const t of active.value) out[t.status]++
    else for (const s of TABLE_STATUSES) out[s] = summary.value[s] ?? 0
    return out
  })

  function byNumber(a: Table, b: Table): number {
    return a.number.localeCompare(b.number, undefined, { numeric: true })
  }

  /** Priority order for the list view (05 §3.3). */
  function sortedByPriority(items: Table[]): Table[] {
    return [...items].sort((a, b) => {
      const d = STATUS_PRIORITY[a.status] - STATUS_PRIORITY[b.status]
      if (d) return d
      // longest-waiting first inside a status
      return (a.status_since ?? '').localeCompare(b.status_since ?? '') || byNumber(a, b)
    })
  }

  function reset(id: number | null): void {
    venueId.value = id
    tables.value = {}
    summary.value = {}
    queue.value = null
    nextFree.value = null
    devices.value = { online: 0, offline: 0 }
    alerts.value = []
    loaded.value = false
    error.value = false
  }

  function applyState(state: HallState, receivedAt = Date.now()): void {
    const next: Record<number, Table> = {}
    for (const t of state.tables) next[t.id] = t
    tables.value = next
    summary.value = state.summary ?? {}
    queue.value = state.queue ?? null
    nextFree.value = state.next_free ?? null
    devices.value = state.devices ?? { online: 0, offline: 0 }
    const server = Date.parse(state.server_time)
    if (Number.isFinite(server)) offsetMs.value = server - receivedAt
    lastSyncAt.value = receivedAt
    loaded.value = true
    error.value = false
  }

  /** `TableUpdated`: replace the table by id. */
  function applyTableUpdated(p: TableUpdatedPayload): void {
    if (!p?.table) return
    tables.value = { ...tables.value, [p.table.id]: p.table }
  }

  function applySummary(p: SummaryPayload): void {
    if (p?.summary) summary.value = p.summary
    nextFree.value = p?.next_free ?? null
  }

  function raiseAlert(n: AppNotification): boolean {
    if (alerts.value.some((a) => a.id === n.id)) return false
    alerts.value = [n, ...alerts.value]
    return true
  }
  function resolveAlert(n: Pick<AppNotification, 'id'> & { data?: { alert_id?: unknown } }): void {
    const alertId = n.data?.alert_id
    alerts.value = alerts.value.filter(
      (a) => a.id !== n.id && (alertId === undefined || a.data?.alert_id !== alertId),
    )
  }
  function dismissAlert(id: string): void {
    alerts.value = alerts.value.filter((a) => a.id !== id)
  }

  function tableByNumber(number: string): Table | undefined {
    return list.value.find((t) => t.number === number)
  }

  return {
    venueId,
    tables,
    summary,
    queue,
    nextFree,
    devices,
    alerts,
    connection,
    realtimeAvailable,
    loaded,
    loading,
    error,
    offsetMs,
    lastSyncAt,
    list,
    active,
    counts,
    sortedByPriority,
    reset,
    applyState,
    applyTableUpdated,
    applySummary,
    raiseAlert,
    resolveAlert,
    dismissAlert,
    tableByNumber,
  }
})

export type { TableStatus }
