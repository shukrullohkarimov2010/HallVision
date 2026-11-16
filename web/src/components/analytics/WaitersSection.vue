<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { analyticsApi, type AnalyticsParams, type WaiterRow } from '@/api/analytics'
import Icon from '@/components/ui/Icon.vue'
import { useAsyncData } from '@/composables/useAsyncData'
import { formatDuration } from '@/lib/time'
import SectionState from './SectionState.vue'

/** Waiter KPI table, sortable (feature `waiter_kpi`; a waiter sees only their own row, the server enforces it). */
const props = defineProps<{ params: AnalyticsParams }>()
const { t } = useI18n()
const res = useAsyncData(
  () => props.params,
  () => analyticsApi.waiters(props.params),
)

type Col =
  | 'name'
  | 'alerts_received'
  | 'alerts_accepted'
  | 'response_avg_sec'
  | 'response_p90_sec'
  | 'sessions_served'
  | 'false_alarms'
const sort = ref<{ col: Col; dir: 1 | -1 }>({ col: 'alerts_accepted', dir: -1 })
const COLS: Col[] = [
  'name',
  'alerts_received',
  'alerts_accepted',
  'response_avg_sec',
  'response_p90_sec',
  'sessions_served',
  'false_alarms',
]
const LABEL: Record<Col, string> = {
  name: 'analytics.waiters.name',
  alerts_received: 'analytics.waiters.received',
  alerts_accepted: 'analytics.waiters.accepted',
  response_avg_sec: 'analytics.waiters.reaction',
  response_p90_sec: 'analytics.waiters.p90',
  sessions_served: 'analytics.waiters.served',
  false_alarms: 'analytics.waiters.false',
}

function val(r: WaiterRow, c: Col): number | string {
  if (c === 'name') return r.user.name ?? ''
  return r[c] ?? -1
}
const rows = computed(() =>
  [...(res.data.value?.waiters ?? [])].sort((a, b) => {
    const x = val(a, sort.value.col)
    const y = val(b, sort.value.col)
    return (typeof x === 'string' ? x.localeCompare(String(y)) : x - (y as number)) * sort.value.dir
  }),
)
function setSort(c: Col): void {
  sort.value = {
    col: c,
    dir: sort.value.col === c ? (sort.value.dir === 1 ? -1 : 1) : c === 'name' ? 1 : -1,
  }
}
const clock = (s: number | null) => (s == null ? '—' : formatDuration(s))
</script>

<template>
  <SectionState
    :loading="res.loading.value"
    :error="res.error.value"
    :empty="!rows.length"
    @retry="res.reload()"
  >
    <section class="hv-surface overflow-x-auto" data-testid="analytics-waiters">
      <table class="w-full min-w-[640px] border-collapse text-left">
        <thead>
          <tr
            class="border-b border-[var(--line)] bg-[var(--surface-2)]/60 text-small text-[var(--muted)]"
          >
            <th
              v-for="c in COLS"
              :key="c"
              :aria-sort="sort.col === c ? (sort.dir === 1 ? 'ascending' : 'descending') : 'none'"
              class="px-4 py-2 font-medium"
              :class="c === 'name' ? '' : 'text-right'"
            >
              <button
                type="button"
                class="inline-flex items-center gap-1 font-medium hover:text-[var(--ink)]"
                :data-testid="`waiters-sort-${c}`"
                @click="setSort(c)"
              >
                {{ t(LABEL[c]) }}
                <Icon
                  v-if="sort.col === c"
                  name="chevronDown"
                  :size="14"
                  :class="sort.dir === 1 ? 'rotate-180' : ''"
                />
              </button>
            </th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="r in rows"
            :key="r.user.id"
            class="border-b border-[var(--line)] last:border-0"
            :data-testid="`waiter-row-${r.user.id}`"
          >
            <td class="px-4 py-3 font-medium">{{ r.user.name }}</td>
            <td class="tabular px-4 py-3 text-right">{{ r.alerts_received }}</td>
            <td class="tabular px-4 py-3 text-right">{{ r.alerts_accepted }}</td>
            <td class="tabular px-4 py-3 text-right">{{ clock(r.response_avg_sec) }}</td>
            <td class="tabular px-4 py-3 text-right">{{ clock(r.response_p90_sec) }}</td>
            <td class="tabular px-4 py-3 text-right">{{ r.sessions_served }}</td>
            <td class="tabular px-4 py-3 text-right">{{ r.false_alarms }}</td>
          </tr>
        </tbody>
      </table>
    </section>
  </SectionState>
</template>
