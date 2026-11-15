<script setup lang="ts">
import { onBeforeUnmount, onMounted } from 'vue'
import { RouterView } from 'vue-router'
import { useUiStore } from '@/stores/ui'

/** Kiosk layout: always dark, no navigation (05 §3.3). */
const ui = useUiStore()
onMounted(() => {
  ui.forceDark = true
})
onBeforeUnmount(() => {
  ui.forceDark = false
})
</script>

<template>
  <div data-testid="layout-hallscreen" class="min-h-dvh bg-[#0B1220] text-[#E6EBF5]">
    <RouterView />
  </div>
</template>
