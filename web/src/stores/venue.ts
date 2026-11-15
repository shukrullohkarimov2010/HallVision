import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import type { Venue } from '@/api/types'
import { venuesApi } from '@/api/venues'

const VENUE_KEY = 'hv_venue'

export const useVenueStore = defineStore('venue', () => {
  const venues = ref<Venue[]>([])
  const loaded = ref(false)
  const loading = ref(false)
  const error = ref(false)
  const currentId = ref<number | null>(Number(localStorage.getItem(VENUE_KEY)) || null)

  const current = computed(
    () => venues.value.find((v) => v.id === currentId.value) ?? venues.value[0] ?? null,
  )
  const timezone = computed(() => current.value?.timezone ?? 'Asia/Almaty')

  function select(id: number | null): void {
    currentId.value = id
    if (id === null) localStorage.removeItem(VENUE_KEY)
    else localStorage.setItem(VENUE_KEY, String(id))
  }

  async function load(force = false): Promise<void> {
    if (loaded.value && !force) return
    loading.value = true
    error.value = false
    try {
      venues.value = await venuesApi.list()
      loaded.value = true
      if (current.value && current.value.id !== currentId.value) select(current.value.id)
    } catch {
      error.value = true
    } finally {
      loading.value = false
    }
  }

  function byId(id: number): Venue | null {
    return venues.value.find((v) => v.id === id) ?? null
  }

  function upsert(v: Venue): void {
    const i = venues.value.findIndex((x) => x.id === v.id)
    if (i >= 0) venues.value[i] = v
    else venues.value.push(v)
  }

  function reset(): void {
    venues.value = []
    loaded.value = false
  }

  return {
    venues,
    loaded,
    loading,
    error,
    currentId,
    current,
    timezone,
    select,
    load,
    byId,
    upsert,
    reset,
  }
})
