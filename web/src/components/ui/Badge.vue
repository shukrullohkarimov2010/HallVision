<script setup lang="ts">
withDefaults(
  defineProps<{ tone?: 'neutral' | 'success' | 'danger' | 'warning' | 'info' | 'violet' }>(),
  {
    tone: 'neutral',
  },
)
</script>

<template>
  <span
    class="inline-flex items-center gap-1 rounded-full px-2.5 py-0.5 text-small font-semibold whitespace-nowrap"
    :class="{
      'bg-[var(--surface-2)] text-[var(--ink-2)]': tone === 'neutral',
      'bg-green-500/12 text-green-700 dark:text-green-400': tone === 'success',
      'bg-red-500/12 text-red-700 dark:text-red-400': tone === 'danger',
      'bg-amber-500/15 text-amber-800 dark:text-amber-300': tone === 'warning',
      'bg-blue-500/12 text-blue-700 dark:text-blue-300': tone === 'info',
      'bg-purple-500/12 text-purple-700 dark:text-purple-300': tone === 'violet',
    }"
  >
    <slot />
  </span>
</template>
