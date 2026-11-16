<script setup lang="ts">
import { computed } from 'vue'
import { useChartTheme } from '@/composables/useChartTheme'
import { barOption } from '@/lib/chartOptions'
import EChart from './EChart.vue'

/** One measure per category (tables, hours). Horizontal for long category lists. */
const props = withDefaults(
  defineProps<{
    categories: string[]
    values: (number | null)[]
    name: string
    format: (v: number) => string
    label: string
    horizontal?: boolean
    height?: number
    testid?: string
    accent?: boolean
  }>(),
  { horizontal: false, height: 280, testid: undefined, accent: false },
)
const theme = useChartTheme()
const option = computed(() =>
  barOption({
    theme: theme.value,
    categories: props.categories,
    format: props.format,
    horizontal: props.horizontal,
    series: [
      {
        name: props.name,
        data: props.values,
        color: props.accent ? theme.value.accent : theme.value.primary,
      },
    ],
  }),
)
</script>

<template>
  <EChart :option="option" :height="height" :label="label" :testid="testid" />
</template>
