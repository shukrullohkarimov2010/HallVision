import { onBeforeUnmount, ref, watch, type Ref } from 'vue'
import { toApiError, type ApiError } from '@/api/errors'

/**
 * Loads data for a reactive key: `load()` is called on the first run and whenever `key()` changes; a response that
 * arrives after a newer request was started is ignored (fast filter changes never show stale data).
 */
export function useAsyncData<T>(key: () => unknown, load: () => Promise<T>) {
  const data = ref<T | null>(null) as Ref<T | null>
  const loading = ref(true)
  const error = ref<ApiError | null>(null)
  let seq = 0
  let alive = true
  onBeforeUnmount(() => (alive = false))

  async function run(): Promise<void> {
    const mine = ++seq
    loading.value = true
    error.value = null
    try {
      const res = await load()
      if (alive && mine === seq) data.value = res
    } catch (e) {
      if (alive && mine === seq) {
        error.value = toApiError(e)
        data.value = null
      }
    } finally {
      if (alive && mine === seq) loading.value = false
    }
  }

  watch(() => JSON.stringify(key()), run, { immediate: true })
  return { data, loading, error, reload: run }
}
