<script setup lang="ts">
defineProps<{ title: string; subtitle?: string }>()
</script>

<template>
  <header class="flex flex-wrap items-end justify-between gap-3">
    <div class="min-w-0">
      <h2 class="text-[22px] leading-[30px] font-semibold tracking-[-0.01em]">{{ title }}</h2>
      <p v-if="subtitle" class="text-[var(--muted)]">{{ subtitle }}</p>
    </div>
    <div v-if="$slots.default" class="flex flex-wrap items-center gap-2"><slot /></div>
  </header>
</template>
