<script setup lang="ts" generic="T extends string">
const props = defineProps<{
  tabs: { value: T; label: string; testid?: string }[]
  label?: string
}>()
const model = defineModel<T>({ required: true })

function onKey(e: KeyboardEvent, i: number): void {
  const dir = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0
  if (!dir) return
  e.preventDefault()
  const next = props.tabs[(i + dir + props.tabs.length) % props.tabs.length]
  model.value = next.value
  ;(e.currentTarget as HTMLElement).parentElement
    ?.querySelectorAll<HTMLElement>('[role=tab]')
    [(i + dir + props.tabs.length) % props.tabs.length]?.focus()
}
</script>

<template>
  <div
    role="tablist"
    :aria-label="label"
    class="flex gap-1 overflow-x-auto border-b border-[var(--line)] [scrollbar-width:none]"
  >
    <button
      v-for="(tab, i) in tabs"
      :key="tab.value"
      type="button"
      role="tab"
      :aria-selected="model === tab.value"
      :tabindex="model === tab.value ? 0 : -1"
      :data-testid="tab.testid"
      class="relative -mb-px shrink-0 border-b-[3px] px-4 py-3 text-body font-semibold transition-colors"
      :class="
        model === tab.value
          ? 'border-brand text-[var(--ink)]'
          : 'border-transparent text-[var(--muted)] hover:text-[var(--ink)]'
      "
      @click="model = tab.value"
      @keydown="onKey($event, i)"
    >
      {{ tab.label }}
    </button>
  </div>
</template>
