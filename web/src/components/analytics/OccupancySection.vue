<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { analyticsApi, type AnalyticsParams } from '@/api/analytics'
import HourlyHeatmap from '@/components/charts/HourlyHeatmap.vue'
import KpiCard from '@/components/charts/KpiCard.vue'
import OccupancyChart from '@/components/charts/OccupancyChart.vue'
import { useAsyncData } from '@/composables/useAsyncData'
import { axisLabel, bucketLabelLong, rangeDays, weekdayNames } from '@/lib/analyticsRange'
import SectionState from './SectionState.vue'

/** Occupancy line + weekday x hour heatmap, peak and average (05 section 3.4). */
const props = defineProps<{ params: AnalyticsParams; tz: string }>()
const { t, locale } = useI18n()

const occ = useAsyncData(
  () => props.params,
  () => analyticsApi.occupancy(props.params),
)
const prof = useAsyncData(
  () => props.params,
  () => analyticsApi.hourlyProfile(props.params),
)

const days = computed(() => rangeDays(props.params))
const g = computed(() => props.params.granularity ?? 'hour')
const series = computed(() => occ.data.value?.series ?? [])
const pct = (v: number | null | undefined) => (v == null ? '—' : `${Math.round(v * 100)}%`)
const guestsMax = computed(() => Math.max(0, ...series.value.map((p) => p.guests_present_max ?? 0)))
</script>

<template>
  <SectionState
    :loading="occ.loading.value"
    :error="occ.error.value"
    :empty="!series.length"
    @retry="occ.reload()"
  >
    <div class="flex flex-col gap-5" data-testid="analytics-occupancy">
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <KpiCard
          :label="t('analytics.occupancy.avg')"
          :value="pct(occ.data.value?.avg_occupancy)"
          testid="analytics-kpi-avg"
        />
        <KpiCard
          :label="t('analytics.occupancy.peak')"
          :value="pct(occ.data.value?.peak?.occupancy)"
          :hint="
            occ.data.value?.peak
              ? bucketLabelLong(occ.data.value.peak.bucket, tz, locale)
              : undefined
          "
          testid="analytics-kpi-peak"
        />
        <KpiCard
          :label="t('analytics.occupancy.guestsMax')"
          :value="String(guestsMax)"
          testid="analytics-kpi-guests"
        />
        <KpiCard
          :label="t('analytics.occupancy.tables')"
          :value="
            String(Math.round(Math.max(0, ...series.map((p) => p.occupied_tables ?? 0)) * 10) / 10)
          "
          testid="analytics-kpi-tables"
        />
      </div>

      <section class="hv-surface p-5">
        <h3 class="mb-2 font-semibold">{{ t('analytics.occupancy.chart') }}</h3>
        <OccupancyChart
          :categories="series.map((p) => axisLabel(p.bucket, g, days, tz, locale))"
          :current="series.map((p) => p.occupancy)"
          :current-label="t('analytics.occupancy.title')"
        />
      </section>

      <section v-if="(prof.data.value?.matrix ?? []).length" class="hv-surface p-5">
        <h3 class="font-semibold">{{ t('analytics.occupancy.heatmap') }}</h3>
        <p class="mb-2 text-small text-[var(--muted)]">
          {{ t('analytics.occupancy.heatmapHint') }}
        </p>
        <HourlyHeatmap :matrix="prof.data.value!.matrix" :weekdays="weekdayNames(locale)" />
      </section>
    </div>
  </SectionState>
</template>
