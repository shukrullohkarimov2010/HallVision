<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useChartTheme } from '@/composables/useChartTheme'
import { lineOption } from '@/lib/chartOptions'
import EChart from './EChart.vue'

/** Average and p90 waiting time over the period, in minutes (one axis, two lines). */
const props = defineProps<{
  categories: string[]
  avg: (number | null)[]
  p90: (number | null)[]
}>()
const { t } = useI18n()
const theme = useChartTheme()
const toMin = (a: (number | null)[]) =>
  a.map((v) => (v === null ? null : Math.round((v / 60) * 10) / 10))

const option = computed(() =>
  lineOption({
    theme: theme.value,
    categories: props.categories,
    format: (v) => t('common.minutes', { n: Math.round(v * 10) / 10 }),
    series: [
      {
        name: t('analytics.waiting.p90'),
        data: toMin(props.p90),
        color: theme.value.accent,
        dashed: true,
      },
      {
        name: t('analytics.waiting.avg'),
        data: toMin(props.avg),
        color: theme.value.primary,
        area: true,
      },
    ],
  }),
)
</script>

<template>
  <EChart :option="option" :label="t('analytics.waiting.chart')" testid="analytics-waiting-chart" />
</template>
