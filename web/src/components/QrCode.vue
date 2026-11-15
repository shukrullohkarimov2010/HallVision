<script setup lang="ts">
import QRCode from 'qrcode'
import { ref, watchEffect } from 'vue'

const props = withDefaults(defineProps<{ value: string; size?: number; label?: string }>(), {
  size: 160,
  label: undefined,
})
const svg = ref('')

watchEffect(async () => {
  try {
    svg.value = await QRCode.toString(props.value, {
      type: 'svg',
      margin: 1,
      width: props.size,
      color: { dark: '#0B1220', light: '#FFFFFF' },
    })
  } catch {
    svg.value = ''
  }
})
</script>

<template>
  <!-- eslint-disable vue/no-v-html -- SVG generated locally by the qrcode library, no user HTML -->
  <div
    role="img"
    :aria-label="label"
    class="inline-block overflow-hidden rounded-xl bg-white p-1"
    :style="{ width: `${size}px` }"
    v-html="svg"
  />
</template>
