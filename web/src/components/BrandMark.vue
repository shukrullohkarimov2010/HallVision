<script setup lang="ts">
/** The mark: a top-down table with four chairs, one of them lit (a table that needs attention). */
const brand = ['Hall', 'Vision'] as const
withDefaults(defineProps<{ size?: number; wordmark?: boolean }>(), { size: 28, wordmark: true })
</script>

<template>
  <span class="inline-flex items-center gap-2.5">
    <svg :width="size" :height="size" viewBox="0 0 32 32" aria-hidden="true">
      <rect x="0" y="0" width="32" height="32" rx="10" fill="#0B6B5D" />
      <rect
        x="10"
        y="10"
        width="12"
        height="12"
        rx="3.5"
        fill="none"
        stroke="#FFFFFF"
        stroke-width="2"
      />
      <rect x="13" y="4" width="6" height="3.2" rx="1.6" fill="#F59E0B" />
      <rect x="13" y="24.8" width="6" height="3.2" rx="1.6" fill="#FFFFFF" fill-opacity="0.55" />
      <rect x="4" y="13" width="3.2" height="6" rx="1.6" fill="#FFFFFF" fill-opacity="0.55" />
      <rect x="24.8" y="13" width="3.2" height="6" rx="1.6" fill="#FFFFFF" fill-opacity="0.55" />
    </svg>
    <span v-if="wordmark" class="text-[18px] font-extrabold tracking-[-0.03em]">
      {{ brand[0] }}<span class="font-semibold text-brand">{{ brand[1] }}</span>
    </span>
  </span>
</template>
