import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { toApiError } from '@/api/errors'
import { shiftsApi, type ShiftDto } from '@/api/shifts'
import type { Table } from '@/api/types'
import { waiterKpiApi, type WaiterKpiRow } from '@/api/waiter'
import { localDateISO } from '@/lib/time'
import { useAuthStore } from './auth'
import { useHallStore } from './hall'

/** Pure: tables of the shift's assignments (zones and single tables). Without assignments → null (no filter). */
export function assignedTables(
  tables: Table[],
  assignments: ShiftDto['assignments'],
): Table[] | null {
  if (!assignments.length) return null
  const zones = new Set(assignments.filter((a) => a.zone_id).map((a) => a.zone_id as number))
  const ids = new Set(assignments.filter((a) => a.table_id).map((a) => a.table_id as number))
  return tables.filter((t) => ids.has(t.id) || (t.zone_id !== null && zones.has(t.zone_id)))
}

/** The waiter's shift, assignments and personal KPIs (05 §3.9). */
export const useWaiterStore = defineStore('waiter', () => {
  const shift = ref<ShiftDto | null>(null)
  const loaded = ref(false)
  const loading = ref(false)
  const busy = ref(false)
  const kpi = ref<WaiterKpiRow | null>(null)
  /** `unavailable` when the plan has no KPI feature or the role may not read it. */
  const kpiState = ref<'idle' | 'ok' | 'unavailable'>('idle')

  const mine = computed<Table[] | null>(() => {
    const hall = useHallStore()
    return shift.value ? assignedTables(hall.active, shift.value.assignments) : null
  })

  async function load(venueId: number): Promise<void> {
    const auth = useAuthStore()
    loading.value = !loaded.value
    try {
      const list = await shiftsApi.list(venueId, { active: true })
      shift.value = list.find((s) => s.user.id === auth.user?.id) ?? list[0] ?? null
      loaded.value = true
    } catch {
      /* keep the last known shift (offline) */
    } finally {
      loading.value = false
    }
  }

  async function start(venueId: number): Promise<ShiftDto> {
    busy.value = true
    try {
      shift.value = await shiftsApi.start(venueId)
      return shift.value
    } catch (e) {
      throw toApiError(e)
    } finally {
      busy.value = false
    }
  }

  async function end(): Promise<void> {
    if (!shift.value) return
    busy.value = true
    try {
      await shiftsApi.end(shift.value.id)
      shift.value = null
    } catch (e) {
      throw toApiError(e)
    } finally {
      busy.value = false
    }
  }

  /** KPIs since the local day the shift started (own row only: the server limits a waiter to themselves). */
  async function loadKpi(venueId: number, tz: string): Promise<void> {
    const auth = useAuthStore()
    const now = new Date()
    const from = localDateISO(shift.value ? new Date(shift.value.started_at) : now, tz)
    const to = localDateISO(now, tz)
    try {
      const res = await waiterKpiApi.mine(venueId, from, to)
      kpi.value = res.waiters.find((w) => w.user.id === auth.user?.id) ?? null
      kpiState.value = 'ok'
    } catch {
      kpi.value = null
      kpiState.value = 'unavailable'
    }
  }

  function reset(): void {
    shift.value = null
    loaded.value = false
    kpi.value = null
    kpiState.value = 'idle'
  }

  return { shift, loaded, loading, busy, kpi, kpiState, mine, load, start, end, loadKpi, reset }
})
