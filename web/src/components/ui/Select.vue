<script setup lang="ts" generic="T extends string | number | null">
import { useId } from 'vue'

withDefaults(
  defineProps<{
    label?: string
    options: { value: T; label: string; disabled?: boolean }[]
    error?: string
    testid?: string
    size?: 'sm' | 'md'
    disabled?: boolean
  }>(),
  { label: undefined, error: undefined, testid: undefined, size: 'md', disabled: false },
)
const model = defineModel<T>()
const id = useId()
</script>

<template>
  <div class="flex flex-col gap-1.5">
    <label v-if="label" :for="id" class="text-small font-semibold text-[var(--ink-2)]">{{
      label
    }}</label>
    <div class="relative">
      <select
        :id="id"
        v-model="model"
        :data-testid="testid"
        :disabled="disabled"
        :aria-invalid="error ? 'true' : undefined"
        class="w-full appearance-none rounded-[var(--radius-control)] border bg-[var(--surface)] pr-9 pl-4 text-[var(--ink)] focus:outline-none focus-visible:border-[var(--focus)] focus-visible:ring-2 focus-visible:ring-[var(--focus)]/30 disabled:opacity-60"
        :class="[
          size === 'sm' ? 'h-9 text-small' : 'h-12 text-body',
          error ? 'border-red-500' : 'border-[var(--line-strong)]',
        ]"
      >
        <option v-for="o in options" :key="String(o.value)" :value="o.value" :disabled="o.disabled">
          {{ o.label }}
        </option>
      </select>
      <svg
        class="pointer-events-none absolute top-1/2 right-3 size-4 -translate-y-1/2 text-[var(--muted)]"
        viewBox="0 0 24 24"
        fill="none"
        stroke="currentColor"
        stroke-width="2"
        aria-hidden="true"
      >
        <path d="M6 9l6 6 6-6" />
      </svg>
    </div>
    <p v-if="error" class="text-small text-red-600 dark:text-red-400" role="alert">{{ error }}</p>
  </div>
</template>
