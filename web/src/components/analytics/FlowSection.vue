<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { analyticsApi, type AnalyticsParams } from '@/api/analytics'
import FlowChart from '@/components/charts/FlowChart.vue'
import KpiCard from '@/components/charts/KpiCard.vue'
import { useAsyncData } from '@/composables/useAsyncData'
import { axisLabel, rangeDays } from '@/lib/analyticsRange'
import SectionState from './SectionState.vue'

/** Guest flow in/out per bucket and the queue (the "lost guests" card is not part of the MVP). */
const props = defineProps<{ params: AnalyticsParams; tz: string }>()
const { t, locale } = useI18n()
const res = useAsyncData(
  () => props.params,
  () => analyticsApi.flow(props.params),
)
const days = computed(() => rangeDays(props.params))
const g = computed(() => props.params.granularity ?? 'hour')
const series = computed(() => res.data.value?.series ?? [])
const outKnown = computed(() => series.value.some((p) => p.out !== null))
</script>

<template>
  <SectionState
    :loading="res.loading.value"
    :error="res.error.value"
    :empty="!series.length"
    @retry="res.reload()"
  >
    <div v-if="res.data.value" class="flex flex-col gap-5" data-testid="analytics-flow">
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <KpiCard
          :label="t('analytics.flow.inTotal')"
          :value="String(res.data.value.in_total)"
          testid="analytics-kpi-in"
        />
        <KpiCard
          :label="t('analytics.flow.queueAvg')"
          :value="res.data.value.queue ? String(res.data.value.queue.avg_len) : '—'"
        />
        <KpiCard
          :label="t('analytics.flow.queueMax')"
          :value="res.data.value.queue ? String(res.data.value.queue.max_len) : '—'"
        />
        <KpiCard
          :label="t('analytics.flow.queueWait')"
          :value="
            res.data.value.queue
              ? t('common.minutes', { n: res.data.value.queue.avg_wait_min })
              : '—'
          "
          :hint="res.data.value.queue ? undefined : t('analytics.flow.queueOff')"
        />
      </div>
      <section class="hv-surface p-5">
        <h3 class="mb-2 font-semibold">{{ t('analytics.flow.chart') }}</h3>
        <FlowChart
          :categories="series.map((p) => axisLabel(p.bucket, g, days, tz, locale))"
          :inn="series.map((p) => p.in)"
          :out="series.map((p) => p.out)"
        />
        <p v-if="!outKnown" class="mt-2 text-small text-[var(--muted)]">
          {{ t('analytics.flow.outUnknown') }}
        </p>
      </section>
    </div>
  </SectionState>
</template>
