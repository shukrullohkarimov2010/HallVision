<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { analyticsApi, type AnalyticsParams } from '@/api/analytics'
import StatusBadge from '@/components/hall/StatusBadge.vue'
import OccupancyChart from '@/components/charts/OccupancyChart.vue'
import { useAsyncData } from '@/composables/useAsyncData'
import { useVenueTime } from '@/composables/useVenueTime'
import { bucketLabel } from '@/lib/analyticsRange'
import type { TableStatus } from '@/api/types'
import SectionState from './SectionState.vue'

/** Forecast (feature `forecast`): when each busy table frees up, and the expected load of the next hours. */
const props = defineProps<{ params: AnalyticsParams; tz: string }>()
const { t, locale } = useI18n()
const { time } = useVenueTime(() => props.tz)
const res = useAsyncData(
  () => props.params.venue_id,
  () => analyticsApi.forecast({ venue_id: props.params.venue_id }),
)

const tables = computed(() =>
  [...(res.data.value?.tables ?? [])]
    .filter((x) => x.predicted_free_at)
    .sort((a, b) => (a.minutes_left ?? 1e9) - (b.minutes_left ?? 1e9)),
)
const hours = computed(() => res.data.value?.flow_next_hours ?? [])
const maxLeft = computed(() => Math.max(30, ...tables.value.map((x) => x.minutes_left ?? 0)))
</script>

<template>
  <SectionState
    :loading="res.loading.value"
    :error="res.error.value"
    :empty="!tables.length && !hours.length"
    @retry="res.reload()"
  >
    <div class="flex flex-col gap-5" data-testid="analytics-forecast">
      <section class="hv-surface overflow-x-auto">
        <h3 class="border-b border-[var(--line)] px-5 py-3 font-semibold">
          {{ t('analytics.forecast.tables') }}
        </h3>
        <p v-if="!tables.length" class="p-5 text-[var(--muted)]">
          {{ t('analytics.forecast.noBusy') }}
        </p>
        <table v-else class="w-full min-w-[520px] border-collapse text-left">
          <thead>
            <tr class="text-small text-[var(--muted)]">
              <th class="px-5 py-2 font-medium">{{ t('events.cols.table') }}</th>
              <th class="px-3 py-2 font-medium">{{ t('admin.status') }}</th>
              <th class="px-3 py-2 font-medium">{{ t('analytics.forecast.freeAt') }}</th>
              <th class="px-3 py-2 font-medium">{{ t('analytics.forecast.left') }}</th>
            </tr>
          </thead>
          <tbody>
            <tr
              v-for="r in tables"
              :key="r.table_id"
              class="border-t border-[var(--line)]"
              :data-testid="`forecast-row-${r.number}`"
            >
              <td class="tabular px-5 py-2.5 text-[16px] font-semibold">{{ r.number }}</td>
              <td class="px-3 py-2.5">
                <StatusBadge :status="r.status as TableStatus" size="sm" />
              </td>
              <td class="tabular px-3 py-2.5">{{ time(r.predicted_free_at) }}</td>
              <td class="px-3 py-2.5">
                <span class="flex items-center gap-3">
                  <span class="tabular w-16 font-medium">{{
                    t('common.minutes', { n: r.minutes_left ?? 0 })
                  }}</span>
                  <span class="h-1.5 flex-1 overflow-hidden rounded-full bg-[var(--surface-2)]">
                    <span
                      class="block h-full rounded-full bg-brand"
                      :style="{
                        width: `${Math.min(100, ((r.minutes_left ?? 0) / maxLeft) * 100)}%`,
                      }"
                    />
                  </span>
                </span>
              </td>
            </tr>
          </tbody>
        </table>
      </section>

      <section v-if="hours.length" class="hv-surface p-5">
        <h3 class="mb-2 font-semibold">{{ t('analytics.forecast.nextHours') }}</h3>
        <OccupancyChart
          :categories="hours.map((h) => bucketLabel(h.hour, 'hour', tz, locale))"
          :current="hours.map((h) => h.expected_occupancy)"
          :current-label="t('analytics.forecast.expected')"
          testid="analytics-forecast-chart"
        />
      </section>
    </div>
  </SectionState>
</template>
