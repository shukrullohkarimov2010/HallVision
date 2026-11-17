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
  <div data-testid="layout-hallscreen" class="min-h-dvh bg-[#0a1411] text-[#E8F1EC]">
    <RouterView />
  </div>
</template>
