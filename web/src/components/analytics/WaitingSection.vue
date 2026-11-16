<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { analyticsApi, type AnalyticsParams } from '@/api/analytics'
import BarsChart from '@/components/charts/BarsChart.vue'
import KpiCard from '@/components/charts/KpiCard.vue'
import WaitingChart from '@/components/charts/WaitingChart.vue'
import { useAsyncData } from '@/composables/useAsyncData'
import { axisLabel, rangeDays } from '@/lib/analyticsRange'
import { formatDuration } from '@/lib/time'
import SectionState from './SectionState.vue'

/** Waiting time: KPIs (avg, p50, p90, share over threshold), reaction, a chart and the top-10 tables. */
const props = defineProps<{ params: AnalyticsParams; tz: string }>()
const { t, locale } = useI18n()

const wait = useAsyncData(
  () => props.params,
  () => analyticsApi.waiting(props.params),
)
/** The API has no per-table waiting: it is computed from the sessions of the period. */
const sessions = useAsyncData(
  () => [props.params.venue_id, props.params.from, props.params.to],
  () =>
    analyticsApi
      .sessions(props.params.venue_id, props.params.from, props.params.to)
      .catch(() => []),
)

const days = computed(() => rangeDays(props.params))
const g = computed(() => props.params.granularity ?? 'hour')
const clock = (s: number | null | undefined) => (s == null ? '—' : formatDuration(s))
const share = (v: number | null | undefined) => (v == null ? '—' : `${Math.round(v * 100)}%`)

const top = computed(() => {
  const by = new Map<string, { sum: number; n: number }>()
  for (const s of sessions.data.value ?? []) {
    if (s.wait_seconds == null || !s.table_number) continue
    const cur = by.get(s.table_number) ?? { sum: 0, n: 0 }
    cur.sum += s.wait_seconds
    cur.n++
    by.set(s.table_number, cur)
  }
  return [...by.entries()]
    .map(([number, v]) => ({ number, avg: v.sum / v.n }))
    .sort((a, b) => b.avg - a.avg)
    .slice(0, 10)
})
const series = computed(() => wait.data.value?.series ?? [])
const empty = computed(
  () =>
    !wait.data.value || (wait.data.value.avg_sec === null && !series.value.some((p) => p.sessions)),
)
</script>

<template>
  <SectionState
    :loading="wait.loading.value"
    :error="wait.error.value"
    :empty="empty"
    @retry="wait.reload()"
  >
    <div v-if="wait.data.value" class="flex flex-col gap-5" data-testid="analytics-waiting">
      <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        <KpiCard
          :label="t('analytics.waiting.avg')"
          :value="clock(wait.data.value.avg_sec)"
          testid="analytics-kpi-wait-avg"
        />
        <KpiCard :label="t('analytics.waiting.p50')" :value="clock(wait.data.value.p50_sec)" />
        <KpiCard :label="t('analytics.waiting.p90')" :value="clock(wait.data.value.p90_sec)" />
        <KpiCard
          :label="t('analytics.waiting.exceeded')"
          :value="share(wait.data.value.exceeded_share)"
          :hint="t('dashboard.exceeded', { n: wait.data.value.exceeded_count })"
          :tone="(wait.data.value.exceeded_share ?? 0) > 0.1 ? 'danger' : 'default'"
        />
      </div>

      <section class="hv-surface p-5">
        <h3 class="mb-2 font-semibold">{{ t('analytics.waiting.chart') }}</h3>
        <WaitingChart
          :categories="series.map((p) => axisLabel(p.bucket, g, days, tz, locale))"
          :avg="series.map((p) => p.avg_sec)"
          :p90="series.map((p) => p.p90_sec)"
        />
      </section>

      <div class="grid items-start gap-5 lg:grid-cols-2">
        <section class="hv-surface p-5">
          <h3 class="mb-2 font-semibold">{{ t('analytics.waiting.topTables') }}</h3>
          <p v-if="!top.length" class="text-[var(--muted)]">{{ t('analytics.noData') }}</p>
          <BarsChart
            v-else
            horizontal
            :categories="top.map((x) => x.number)"
            :values="top.map((x) => Math.round(x.avg / 6) / 10)"
            :name="t('analytics.waiting.avg')"
            :format="(v) => t('common.minutes', { n: Math.round(v * 10) / 10 })"
            :label="t('analytics.waiting.topTables')"
            :height="Math.max(200, top.length * 32 + 24)"
            testid="analytics-top-tables"
          />
        </section>
        <section class="hv-surface p-5">
          <h3 class="font-semibold">{{ t('analytics.waiting.reaction') }}</h3>
          <p class="mb-3 text-small text-[var(--muted)]">
            {{ t('analytics.waiting.reactionHint') }}
          </p>
          <dl class="grid grid-cols-2 gap-3">
            <div>
              <dt class="text-small text-[var(--muted)]">{{ t('analytics.waiting.avg') }}</dt>
              <dd class="tabular text-[24px] font-semibold">
                {{ clock(wait.data.value.reaction.avg_sec) }}
              </dd>
            </div>
            <div>
              <dt class="text-small text-[var(--muted)]">{{ t('analytics.waiting.p90') }}</dt>
              <dd class="tabular text-[24px] font-semibold">
                {{ clock(wait.data.value.reaction.p90_sec) }}
              </dd>
            </div>
          </dl>
        </section>
      </div>
    </div>
  </SectionState>
</template>
