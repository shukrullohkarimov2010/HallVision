import { computed, onBeforeUnmount, ref } from 'vue'
import { useHallStore } from '@/stores/hall'

/** One shared 1 s tick for every timer on screen. */
const tick = ref(Date.now())
let users = 0
let handle: ReturnType<typeof setInterval> | null = null

/**
 * `now()` in server time (corrected by the offset of the last `hall-state`), reactive once a second.
 * Timers are computed as `now() - started_at`, so they stay right across reconnects and sleeping tabs.
 */
export function useClock() {
  const hall = useHallStore()
  users++
  if (!handle) handle = setInterval(() => (tick.value = Date.now()), 1000)
  onBeforeUnmount(() => {
    users--
    if (users <= 0 && handle) {
      clearInterval(handle)
      handle = null
      users = 0
    }
  })
  const now = computed(() => tick.value + hall.offsetMs)
  return { now }
}
