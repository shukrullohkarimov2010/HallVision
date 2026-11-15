<script setup lang="ts">
withDefaults(defineProps<{ lines?: number; height?: string; block?: boolean }>(), {
  lines: 1,
  height: '14px',
  block: false,
})
</script>

<template>
  <div v-if="block" class="hv-skeleton w-full" :style="{ height }" aria-hidden="true" />
  <div v-else class="flex flex-col gap-2" aria-hidden="true">
    <div
      v-for="i in lines"
      :key="i"
      class="hv-skeleton"
      :style="{ height, width: i === lines && lines > 1 ? '60%' : '100%' }"
    />
  </div>
</template>
