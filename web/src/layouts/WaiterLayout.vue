<script setup lang="ts">
import { onMounted } from 'vue'
import { RouterView } from 'vue-router'
import { useVenueStore } from '@/stores/venue'

const venues = useVenueStore()
onMounted(() => void venues.load())
</script>

<template>
  <div data-testid="layout-waiter" class="min-h-dvh bg-[var(--bg)]">
    <RouterView />
  </div>
</template>
