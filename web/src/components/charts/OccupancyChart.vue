<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useChartTheme } from '@/composables/useChartTheme'
import { lineOption } from '@/lib/chartOptions'
import EChart from './EChart.vue'

/** Occupancy (0..1) over time; optionally a second, quieter line for a typical day (05 section 3.2). */
const props = withDefaults(
  defineProps<{
    categories: string[]
    current: (number | null)[]
    reference?: (number | null)[]
    currentLabel: string
    referenceLabel?: string
    height?: number
    testid?: string
  }>(),
  {
    reference: undefined,
    referenceLabel: undefined,
    height: 280,
    testid: 'analytics-occupancy-chart',
  },
)
const { t } = useI18n()
const theme = useChartTheme()
const pct = (v: number) => `${Math.round(v * 100)}%`

const option = computed(() =>
  lineOption({
    theme: theme.value,
    categories: props.categories,
    format: pct,
    yMax: 1,
    series: [
      ...(props.reference
        ? [
            {
              name: props.referenceLabel ?? '',
              data: props.reference,
              color: theme.value.reference,
              dashed: true,
            },
          ]
        : []),
      { name: props.currentLabel, data: props.current, color: theme.value.primary, area: true },
    ],
  }),
)
const peak = computed(() => Math.max(0, ...props.current.map((v) => v ?? 0)))
const label = computed(() => `${t('analytics.occupancy.chart')}: ${Math.round(peak.value * 100)}%`)
</script>

<template>
  <EChart :option="option" :height="height" :label="label" :testid="testid" />
</template>
