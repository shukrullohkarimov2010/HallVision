<script setup lang="ts">
defineProps<{ label: string; description?: string; testid?: string; disabled?: boolean }>()
const model = defineModel<boolean>({ default: false })
</script>

<template>
  <label
    class="flex cursor-pointer items-start justify-between gap-4"
    :class="disabled ? 'cursor-not-allowed opacity-60' : ''"
  >
    <span class="flex flex-col">
      <span class="text-body font-medium">{{ label }}</span>
      <span v-if="description" class="text-small text-[var(--muted)]">{{ description }}</span>
    </span>
    <button
      type="button"
      role="switch"
      :aria-checked="model"
      :aria-label="label"
      :disabled="disabled"
      :data-testid="testid"
      class="relative mt-0.5 inline-flex h-7 w-12 shrink-0 items-center rounded-full transition-colors"
      :class="model ? 'bg-brand' : 'bg-[var(--line-strong)]'"
      @click="model = !model"
    >
      <span
        class="inline-block size-6 rounded-full bg-white shadow transition-transform"
        :class="model ? 'translate-x-[22px]' : 'translate-x-0.5'"
      />
    </button>
  </label>
</template>
