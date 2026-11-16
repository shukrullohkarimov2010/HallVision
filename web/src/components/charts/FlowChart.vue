<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useChartTheme } from '@/composables/useChartTheme'
import { barOption } from '@/lib/chartOptions'
import EChart from './EChart.vue'

/** Guests in and out per bucket. `out` may be unknown (no entrance line): then only "in" is drawn. */
const props = defineProps<{
  categories: string[]
  inn: (number | null)[]
  out: (number | null)[]
}>()
const { t } = useI18n()
const theme = useChartTheme()
const hasOut = computed(() => props.out.some((v) => v !== null))

const option = computed(() =>
  barOption({
    theme: theme.value,
    categories: props.categories,
    format: (v) => String(Math.round(v)),
    series: [
      { name: t('analytics.flow.in'), data: props.inn, color: theme.value.primary },
      ...(hasOut.value
        ? [{ name: t('analytics.flow.out'), data: props.out, color: theme.value.reference }]
        : []),
    ],
  }),
)
</script>

<template>
  <EChart :option="option" :label="t('analytics.flow.chart')" testid="analytics-flow-chart" />
</template>
