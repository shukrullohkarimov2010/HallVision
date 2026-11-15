<script setup lang="ts">
/** The mark: a top-down table with four chairs, one of them lit amber (a table that needs attention). */
const brand = ['Hall', 'Vision'] as const
withDefaults(defineProps<{ size?: number; wordmark?: boolean }>(), { size: 28, wordmark: true })
</script>

<template>
  <span class="inline-flex items-center gap-2.5">
    <svg :width="size" :height="size" viewBox="0 0 32 32" aria-hidden="true">
      <rect x="1" y="1" width="30" height="30" rx="9" fill="#0B1220" />
      <rect
        x="10"
        y="10"
        width="12"
        height="12"
        rx="3.5"
        fill="none"
        stroke="#E6EBF5"
        stroke-width="2"
      />
      <rect x="13" y="4.5" width="6" height="3" rx="1.5" fill="#F59E0B" />
      <rect x="13" y="24.5" width="6" height="3" rx="1.5" fill="#475569" />
      <rect x="4.5" y="13" width="3" height="6" rx="1.5" fill="#475569" />
      <rect x="24.5" y="13" width="3" height="6" rx="1.5" fill="#475569" />
    </svg>
    <span v-if="wordmark" class="text-[17px] font-semibold tracking-[-0.02em]">
      {{ brand[0] }}<span class="font-normal text-[var(--muted)]">{{ brand[1] }}</span>
    </span>
  </span>
</template>
