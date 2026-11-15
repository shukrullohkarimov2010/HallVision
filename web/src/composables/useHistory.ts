import { computed, ref, type Ref } from 'vue'

/** Snapshot-based undo/redo for editors (`commit` after each finished gesture). */
export function useHistory<T>(state: Ref<T>, limit = 100) {
  const clone = (v: T): T => JSON.parse(JSON.stringify(v)) as T
  const stack = ref<T[]>([clone(state.value)]) as Ref<T[]>
  const index = ref(0)

  const canUndo = computed(() => index.value > 0)
  const canRedo = computed(() => index.value < stack.value.length - 1)

  function commit(): void {
    const snapshot = clone(state.value)
    if (JSON.stringify(snapshot) === JSON.stringify(stack.value[index.value])) return
    stack.value = stack.value.slice(0, index.value + 1)
    stack.value.push(snapshot)
    if (stack.value.length > limit) stack.value.shift()
    index.value = stack.value.length - 1
  }

  function undo(): boolean {
    if (!canUndo.value) return false
    index.value--
    state.value = clone(stack.value[index.value])
    return true
  }

  function redo(): boolean {
    if (!canRedo.value) return false
    index.value++
    state.value = clone(stack.value[index.value])
    return true
  }

  /** Replaces the baseline (after load/save) and forgets the past. */
  function reset(): void {
    stack.value = [clone(state.value)]
    index.value = 0
  }

  return { commit, undo, redo, reset, canUndo, canRedo }
}
