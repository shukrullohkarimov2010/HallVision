<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useChartTheme } from '@/composables/useChartTheme'
import { heatmapOption, matrixCells } from '@/lib/chartOptions'
import EChart from './EChart.vue'

/** Weekday x hour matrix of the average occupancy (05 section 3.4), single-hue ramp, tooltip with the value. */
const props = defineProps<{
  matrix: { dow: number; hour: number; occupancy: number | null }[]
  weekdays: string[]
  height?: number
}>()
const { t } = useI18n()
const theme = useChartTheme()

const hours = computed(() => {
  const present = props.matrix.map((m) => m.hour)
  const from = Math.min(8, ...present, 23)
  const to = Math.max(22, ...present, 0)
  return Array.from({ length: Math.max(1, to - from + 1) }, (_, i) => from + i)
})
const option = computed(() =>
  heatmapOption({
    theme: theme.value,
    rows: props.weekdays,
    hours: hours.value,
    cells: matrixCells(props.matrix, hours.value),
    format: (v) => `${Math.round(v * 100)}%`,
    valueLabel: t('analytics.occupancy.title'),
  }),
)
</script>

<template>
  <EChart
    :option="option"
    :height="height ?? 300"
    :label="t('analytics.occupancy.heatmap')"
    testid="analytics-heatmap"
  />
</template>
