<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { analyticsApi, type AnalyticsParams } from '@/api/analytics'
import BarsChart from '@/components/charts/BarsChart.vue'
import KpiCard from '@/components/charts/KpiCard.vue'
import { useAsyncData } from '@/composables/useAsyncData'
import { formatDuration } from '@/lib/time'
import SectionState from './SectionState.vue'

/** Turnover: sessions, stay, cleaning and idle time, turns per table and a bar per table (05 section 3.4). */
const props = defineProps<{ params: AnalyticsParams }>()
const { t } = useI18n()
const res = useAsyncData(
  () => props.params,
  () => analyticsApi.turnover(props.params),
)
const clock = (s: number | null | undefined) => (s == null ? '—' : formatDuration(s))
const tables = computed(() => (res.data.value?.by_table ?? []).filter((x) => x.number).slice(0, 20))
</script>

<template>
  <SectionState
    :loading="res.loading.value"
    :error="res.error.value"
    :empty="!res.data.value || res.data.value.sessions === 0"
    @retry="res.reload()"
  >
    <div v-if="res.data.value" class="flex flex-col gap-5" data-testid="analytics-turnover">
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-5">
        <KpiCard
          :label="t('analytics.turnover.sessions')"
          :value="String(res.data.value.sessions)"
          testid="analytics-kpi-sessions"
        />
        <KpiCard
          :label="t('analytics.turnover.stay')"
          :value="clock(res.data.value.avg_stay_sec)"
        />
        <KpiCard
          :label="t('analytics.turnover.cleaning')"
          :value="clock(res.data.value.avg_cleaning_sec)"
        />
        <KpiCard
          :label="t('analytics.turnover.idle')"
          :value="clock(res.data.value.avg_idle_sec)"
        />
        <KpiCard
          :label="t('analytics.turnover.turns')"
          :value="String(res.data.value.turns_per_table)"
        />
      </div>
      <section class="hv-surface p-5">
        <h3 class="mb-2 font-semibold">{{ t('analytics.turnover.byTable') }}</h3>
        <BarsChart
          :categories="tables.map((x) => x.number as string)"
          :values="
            tables.map((x) => (x.avg_stay_sec == null ? null : Math.round(x.avg_stay_sec / 6) / 10))
          "
          :name="t('analytics.turnover.stay')"
          :format="(v) => t('common.minutes', { n: Math.round(v) })"
          :label="t('analytics.turnover.byTable')"
          testid="analytics-turnover-chart"
        />
      </section>
    </div>
  </SectionState>
</template>
