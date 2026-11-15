import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import type { Camera, EdgeDevice, Roi, Table, VenueSettings, Zone } from '@/api/types'
import { camerasApi, devicesApi, tablesApi, venuesApi, zonesApi } from '@/api/venues'

export type StepId = 1 | 2 | 3 | 4 | 5 | 6
export const STEP_IDS: StepId[] = [1, 2, 3, 4, 5, 6]

/**
 * Data behind the setup wizard (05 §3.6). Progress is derived from what exists on the server, so every
 * step can be revisited and edited independently, and a half-finished setup resumes where it stopped.
 */
export const useSetupStore = defineStore('setup', () => {
  const venueId = ref<number | null>(null)
  const devices = ref<EdgeDevice[]>([])
  const cameras = ref<Camera[]>([])
  const zones = ref<Zone[]>([])
  const tables = ref<Table[]>([])
  const settings = ref<VenueSettings | null>(null)
  /** table ids that have an ROI, per camera id */
  const roiTables = ref<Record<number, number[]>>({})
  const loading = ref(false)
  const error = ref(false)

  async function load(id: number): Promise<void> {
    if (venueId.value !== id) {
      venueId.value = id
      devices.value = []
      cameras.value = []
      zones.value = []
      tables.value = []
      settings.value = null
      roiTables.value = {}
    }
    loading.value = true
    error.value = false
    try {
      const [d, c, z, t, s] = await Promise.all([
        devicesApi.list(id),
        camerasApi.list(id),
        zonesApi.list(id),
        tablesApi.list(id),
        venuesApi.settings(id),
      ])
      devices.value = d
      cameras.value = c
      zones.value = z
      tables.value = t
      settings.value = s
      await loadRois()
    } catch {
      error.value = true
    } finally {
      loading.value = false
    }
  }

  async function loadRois(): Promise<void> {
    const entries = await Promise.all(
      cameras.value.map(async (c) => {
        try {
          return [c.id, (await camerasApi.rois(c.id)).map((r) => r.table_id)] as const
        } catch {
          return [c.id, []] as const
        }
      }),
    )
    roiTables.value = Object.fromEntries(entries)
  }

  async function refreshDevices(): Promise<void> {
    if (venueId.value) devices.value = await devicesApi.list(venueId.value)
  }
  async function refreshCameras(): Promise<void> {
    if (!venueId.value) return
    cameras.value = await camerasApi.list(venueId.value)
    await loadRois()
  }
  async function refreshTables(): Promise<void> {
    if (!venueId.value) return
    ;[zones.value, tables.value] = await Promise.all([
      zonesApi.list(venueId.value),
      tablesApi.list(venueId.value),
    ])
  }
  function setRois(cameraId: number, rois: Roi[]): void {
    roiTables.value = { ...roiTables.value, [cameraId]: rois.map((r) => r.table_id) }
  }

  const tablesWithRoi = computed(() => {
    const ids = new Set(Object.values(roiTables.value).flat())
    return ids
  })
  const tablesWithoutRoi = computed(() =>
    tables.value.filter((t) => t.is_active && !tablesWithRoi.value.has(t.id)),
  )

  /** Which steps already have what they need (green ticks in the stepper). */
  const done = computed<Record<StepId, boolean>>(() => ({
    1: devices.value.some((d) => d.status === 'online' || d.activated),
    2: cameras.value.length > 0,
    3: tables.value.length > 0,
    4: tables.value.length > 0 && tablesWithoutRoi.value.length === 0,
    5: settings.value !== null && tables.value.length > 0 && tablesWithoutRoi.value.length === 0,
    6: Boolean(settings.value?.onboarded_at),
  }))

  /** First step that still needs attention (where the wizard opens). */
  const firstOpenStep = computed<StepId>(() => {
    for (const id of [1, 2, 3, 4] as StepId[]) if (!done.value[id]) return id
    return done.value[6] ? 6 : 5
  })

  async function markOnboarded(): Promise<void> {
    if (!venueId.value) return
    const at = new Date().toISOString()
    // the API may not accept this key yet; the UI falls back to a local flag then (docs/decisions/web.md)
    const res = await venuesApi.updateSettings(venueId.value, { onboarded_at: at })
    settings.value = {
      ...(settings.value as VenueSettings),
      ...(res ?? {}),
      onboarded_at: res?.onboarded_at ?? at,
    }
  }

  return {
    venueId,
    devices,
    cameras,
    zones,
    tables,
    settings,
    roiTables,
    loading,
    error,
    tablesWithoutRoi,
    done,
    firstOpenStep,
    load,
    loadRois,
    refreshDevices,
    refreshCameras,
    refreshTables,
    setRois,
    markOnboarded,
  }
})
