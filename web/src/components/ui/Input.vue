<script setup lang="ts">
import { computed, useId } from 'vue'

const props = withDefaults(
  defineProps<{
    label?: string
    type?: string
    error?: string
    hint?: string
    placeholder?: string
    autocomplete?: string
    inputmode?: 'text' | 'numeric' | 'email' | 'tel' | 'search' | 'url' | 'decimal' | 'none'
    required?: boolean
    disabled?: boolean
    testid?: string
    min?: number
    max?: number
    maxlength?: number
    autofocus?: boolean
  }>(),
  {
    label: undefined,
    type: 'text',
    error: undefined,
    hint: undefined,
    placeholder: undefined,
    autocomplete: undefined,
    inputmode: undefined,
    required: false,
    disabled: false,
    testid: undefined,
    min: undefined,
    max: undefined,
    maxlength: undefined,
    autofocus: false,
  },
)
const model = defineModel<string | number | null>({ default: '' })
const id = useId()
const describedBy = computed(() =>
  props.error ? `${id}-err` : props.hint ? `${id}-hint` : undefined,
)
</script>

<template>
  <div class="flex flex-col gap-1.5">
    <label v-if="label" :for="id" class="text-small font-semibold text-[var(--ink-2)]">
      {{ label }}
    </label>
    <div class="relative">
      <input
        :id="id"
        v-model="model"
        :type="type"
        :placeholder="placeholder"
        :autocomplete="autocomplete"
        :inputmode="inputmode"
        :required="required"
        :disabled="disabled"
        :min="min"
        :max="max"
        :maxlength="maxlength"
        :autofocus="autofocus"
        :aria-invalid="error ? 'true' : undefined"
        :aria-describedby="describedBy"
        :data-testid="testid"
        class="h-12 w-full rounded-[var(--radius-control)] border bg-[var(--surface)] px-4 text-body text-[var(--ink)] placeholder:text-[var(--muted)] transition-colors focus:outline-none focus-visible:border-[var(--focus)] focus-visible:ring-2 focus-visible:ring-[var(--focus)]/30 disabled:opacity-60"
        :class="error ? 'border-red-500' : 'border-[var(--line-strong)]'"
      />
      <slot name="suffix" />
    </div>
    <p
      v-if="error"
      :id="`${id}-err`"
      class="text-small text-red-600 dark:text-red-400"
      role="alert"
    >
      {{ error }}
    </p>
    <p v-else-if="hint" :id="`${id}-hint`" class="text-small text-[var(--muted)]">{{ hint }}</p>
  </div>
</template>
