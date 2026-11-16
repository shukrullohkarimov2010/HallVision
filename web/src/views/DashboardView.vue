<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRouter } from 'vue-router'
import {
  analyticsApi,
  type Flow,
  type HourlyProfile,
  type Occupancy,
  type Waiting,
} from '@/api/analytics'
import KpiCard from '@/components/charts/KpiCard.vue'
import OccupancyChart from '@/components/charts/OccupancyChart.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Icon from '@/components/ui/Icon.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { useClock } from '@/composables/useClock'
import { useVenueRealtime } from '@/composables/useVenueRealtime'
import { useVenueTime } from '@/composables/useVenueTime'
import { bucketLabel, isoWeekday } from '@/lib/analyticsRange'
import { localDateISO, localHour } from '@/lib/time'
import { formatDuration } from '@/lib/time'
import { timerView } from '@/lib/timer'
import { useHallStore } from '@/stores/hall'
import { useOrgStore } from '@/stores/org'
import { useVenueStore } from '@/stores/venue'

/** Dashboard (05 section 3.2): the venue right now (live) and today against a typical day. */
const { t, locale } = useI18n()
const router = useRouter()
const venues = useVenueStore()
const hall = useHallStore()
const org = useOrgStore()
const { now } = useClock()
const { time } = useVenueTime()

const venueId = computed(() => venues.current?.id ?? 0)
useVenueRealtime(venueId, { alerts: true })

const tz = computed(() => venues.timezone)
const occupancy = ref<Occupancy | null>(null)
const profile = ref<HourlyProfile | null>(null)
const waiting = ref<Waiting | null>(null)
const flow = ref<Flow | null>(null)
const loadingStats = ref(true)
const statsFailed = ref(false)

async function loadStats(): Promise<void> {
  if (!venueId.value) return
  loadingStats.value = true
  statsFailed.value = false
  const today = localDateISO(new Date(), tz.value)
  const day = { venue_id: venueId.value, from: today, to: today }
  const [o, p, w, f] = await Promise.allSettled([
    analyticsApi.occupancy({ ...day, granularity: 'hour' }),
    analyticsApi.hourlyProfile({ venue_id: venueId.value, from: today, to: today }),
    analyticsApi.waiting(day),
    analyticsApi.flow(day),
  ])
  occupancy.value = o.status === 'fulfilled' ? o.value : null
  profile.value = p.status === 'fulfilled' ? p.value : null
  waiting.value = w.status === 'fulfilled' ? w.value : null
  flow.value = f.status === 'fulfilled' ? f.value : null
  statsFailed.value = [o, p, w, f].every((r) => r.status === 'rejected')
  loadingStats.value = false
}

onMounted(async () => {
  await venues.load()
  void loadStats()
})
watch(venueId, () => void loadStats())

/* ---- live numbers ---- */
const total = computed(() => hall.active.length)
const occupied = computed(() => hall.counts.seated + hall.counts.waiting + hall.counts.serving)
const waitingCount = computed(() => hall.counts.waiting)
const pct = (v: number | null | undefined) =>
  v === null || v === undefined ? '—' : `${Math.round(v * 100)}%`
const clock = (sec: number | null | undefined) =>
  sec === null || sec === undefined ? '—' : formatDuration(sec)

/* ---- chart: today vs the typical day (hourly profile of today's weekday) ---- */
const chart = computed(() => {
  const series = occupancy.value?.series ?? []
  const wd = isoWeekday(new Date(), tz.value)
  const byHour = new Map<number, number | null>()
  for (const m of profile.value?.matrix ?? []) {
    if (m.dow === wd || (wd === 7 && m.dow === 0)) byHour.set(m.hour, m.occupancy)
  }
  const hasRef = byHour.size > 0
  return {
    categories: series.map((p) => bucketLabel(p.bucket, 'hour', tz.value, locale.value)),
    current: series.map((p) => p.occupancy),
    reference: hasRef
      ? series.map((p) => byHour.get(localHour(new Date(p.bucket), tz.value)) ?? null)
      : undefined,
  }
})
const chartEmpty = computed(() => !chart.value.current.some((v) => v !== null))

/* ---- alerts (live) ---- */
interface AlertRow {
  key: string
  tableId: number | null
  number: string
  text: string
  sub?: string
  urgent: boolean
}
const alerts = computed<AlertRow[]>(() => {
  const rows: AlertRow[] = []
  const covered = new Set<number>()
  for (const a of hall.alerts) {
    if (a.data?.kind === 'summary') continue
    const tid = a.table_id ?? (typeof a.data?.table_id === 'number' ? a.data.table_id : null)
    if (tid) covered.add(tid)
    rows.push({
      key: `n:${a.id}`,
      tableId: tid,
      number: String(a.data?.table_number ?? hall.tables[tid ?? 0]?.number ?? ''),
      text: a.title,
      sub: a.body,
      urgent: a.type === 'wait_exceeded',
    })
  }
  for (const tb of hall.active) {
    if (tb.status !== 'waiting' || covered.has(tb.id)) continue
    const v = timerView(tb, now.value)
    rows.push({
      key: `t:${tb.id}`,
      tableId: tb.id,
      number: tb.number,
      text: t('hall.alert.waiting', {
        table: tb.number,
        minutes: Math.max(1, Math.floor((v?.elapsed ?? 0) / 60)),
      }),
      urgent: true,
    })
  }
  return rows
})

/* ---- forecast: next free table ---- */
const nextFree = computed(() => {
  const nf = hall.nextFree
  if (!nf) return null
  const tb = hall.tables[nf.table_id]
  const minutes = Math.max(0, Math.round((Date.parse(nf.predicted_free_at) - now.value) / 60_000))
  return { number: tb?.number ?? `#${nf.table_id}`, minutes, at: time(nf.predicted_free_at) }
})

const noDevices = computed(() => hall.loaded && hall.devices.online + hall.devices.offline === 0)
</script>

<template>
  <div class="mx-auto flex max-w-[1180px] flex-col gap-5 p-1 sm:p-2" data-testid="dashboard-view">
    <EmptyState
      v-if="venues.loaded && !venues.venues.length"
      :title="t('dashboard.noVenuesTitle')"
      :text="t('dashboard.noVenuesText')"
      icon="building"
      testid="dashboard-no-venues"
    >
      <Button variant="primary" icon="plus" @click="router.push('/venues/new')">
        {{ t('dashboard.addVenue') }}
      </Button>
    </EmptyState>

    <template v-else>
      <PageHeader
        :title="venues.current?.name ?? t('nav.dashboard')"
        :subtitle="t('dashboard.subtitle')"
      >
        <RouterLink
          v-if="venueId"
          :to="`/venues/${venueId}/hall`"
          class="inline-flex h-9 items-center gap-2 rounded-[var(--radius-control)] border border-[var(--line-strong)] bg-[var(--surface)] px-3 font-medium hover:bg-[var(--surface-2)]"
          data-testid="dashboard-open-hall"
        >
          <Icon name="floor" :size="16" />{{ t('nav.hall') }}
        </RouterLink>
      </PageHeader>

      <ErrorState v-if="statsFailed && hall.error" @retry="loadStats" />

      <p
        v-if="noDevices"
        class="flex flex-wrap items-center gap-3 rounded-[var(--radius-panel)] border border-amber/40 bg-amber/10 p-4"
        data-testid="dashboard-no-devices"
      >
        <Icon name="cpu" class="text-amber-600" />
        <span class="flex-1">{{ t('dashboard.noDevicesText') }}</span>
        <RouterLink
          :to="`/venues/${venueId}/setup`"
          class="inline-flex h-9 items-center rounded-[var(--radius-control)] bg-amber px-3 font-medium text-slate-950 hover:bg-amber-400"
        >
          {{ t('dashboard.connectCameras') }}
        </RouterLink>
      </p>

      <!-- KPIs now / today -->
      <section
        class="grid grid-cols-2 gap-3 lg:grid-cols-3 xl:grid-cols-6"
        :aria-label="t('dashboard.kpi')"
      >
        <KpiCard
          :label="t('dashboard.occupied')"
          :value="hall.loaded ? `${occupied} / ${total}` : '—'"
          :loading="!hall.loaded"
          testid="kpi-occupied"
        />
        <KpiCard
          :label="t('dashboard.waiting')"
          :value="String(waitingCount)"
          :loading="!hall.loaded"
          :tone="waitingCount > 0 ? 'danger' : 'default'"
          testid="kpi-waiting"
        />
        <KpiCard
          :label="t('dashboard.avgOccupancy')"
          :value="pct(occupancy?.avg_occupancy)"
          :loading="loadingStats"
          :hint="
            occupancy?.peak ? t('dashboard.peak', { v: pct(occupancy.peak.occupancy) }) : undefined
          "
          testid="kpi-occupancy"
        />
        <KpiCard
          :label="t('dashboard.avgWait')"
          :value="clock(waiting?.avg_sec)"
          :loading="loadingStats"
          :hint="waiting ? t('dashboard.exceeded', { n: waiting.exceeded_count }) : undefined"
          testid="kpi-wait"
        />
        <KpiCard
          :label="t('dashboard.guestsIn')"
          :value="flow ? String(flow.in_total) : '—'"
          :loading="loadingStats"
          testid="kpi-guests"
        />
        <KpiCard
          :label="t('dashboard.queue')"
          :value="hall.queue ? String(hall.queue.length) : '—'"
          :loading="!hall.loaded"
          :hint="
            hall.queue?.est_wait_min != null
              ? t('hall.queueWait', { n: hall.queue.est_wait_min })
              : hall.queue
                ? undefined
                : t('dashboard.queueOff')
          "
          testid="kpi-queue"
        />
      </section>

      <div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_340px]">
        <!-- chart -->
        <section class="hv-surface p-5" data-testid="dashboard-chart">
          <h3 class="font-semibold">{{ t('dashboard.chartTitle') }}</h3>
          <p class="mb-2 text-small text-[var(--muted)]">{{ t('dashboard.chartHint') }}</p>
          <Skeleton v-if="loadingStats" block height="280px" />
          <div
            v-else-if="chartEmpty"
            class="grid h-[280px] place-items-center text-center text-[var(--muted)]"
            data-testid="dashboard-chart-empty"
          >
            {{ t('analytics.noData') }}
          </div>
          <OccupancyChart
            v-else
            :categories="chart.categories"
            :current="chart.current"
            :reference="chart.reference"
            :current-label="t('dashboard.today')"
            :reference-label="t('dashboard.typicalDay')"
          />
        </section>

        <div class="flex flex-col gap-5">
          <!-- next free table -->
          <section
            v-if="org.feature('forecast')"
            class="hv-surface p-5"
            data-testid="dashboard-next-free"
          >
            <h3 class="font-semibold">{{ t('dashboard.nextFree') }}</h3>
            <p v-if="nextFree" class="mt-2">
              <span class="tabular text-[34px] leading-10 font-semibold tracking-[-0.02em]">{{
                nextFree.number
              }}</span>
              <span class="ml-2 text-[var(--ink-2)]">{{
                t('hall.nextFreeIn', { n: nextFree.minutes })
              }}</span>
              <span class="tabular ml-1 text-small text-[var(--muted)]">{{
                `~${nextFree.at}`
              }}</span>
            </p>
            <p v-else class="mt-2 text-[var(--muted)]">{{ t('hall.nextFreeNone') }}</p>
          </section>

          <!-- alerts -->
          <section class="hv-surface p-5" data-testid="dashboard-alerts">
            <h3 class="flex items-center gap-2 font-semibold">
              {{ t('dashboard.alerts') }}
              <Badge v-if="alerts.length" tone="danger">{{ alerts.length }}</Badge>
            </h3>
            <p v-if="!alerts.length" class="mt-2 text-[var(--muted)]">
              {{ t('dashboard.noAlerts') }}
            </p>
            <ul v-else class="mt-3 flex flex-col gap-2">
              <li v-for="a in alerts" :key="a.key">
                <RouterLink
                  :to="`/venues/${venueId}/hall`"
                  class="flex items-start gap-3 rounded-[var(--radius-control)] p-2 hover:bg-[var(--surface-2)]"
                  :data-testid="`dashboard-alert-${a.number}`"
                >
                  <span
                    class="tabular grid min-h-9 min-w-9 place-items-center rounded-lg px-1.5 text-body font-semibold text-white"
                    :class="
                      a.urgent
                        ? 'animate-pulse-wait bg-status-waiting'
                        : 'bg-status-cleaning !text-slate-900'
                    "
                    >{{ a.number }}</span
                  >
                  <span class="min-w-0 flex-1">
                    <span class="block font-medium">{{ a.text }}</span>
                    <span v-if="a.sub" class="block text-small text-[var(--muted)]">{{
                      a.sub
                    }}</span>
                  </span>
                </RouterLink>
              </li>
            </ul>
          </section>

          <!-- devices -->
          <section class="hv-surface p-5" data-testid="dashboard-devices">
            <h3 class="font-semibold">{{ t('dashboard.devices') }}</h3>
            <div class="mt-3 flex items-center gap-6">
              <p>
                <span class="tabular text-[24px] font-semibold text-status-free">{{
                  hall.devices.online
                }}</span>
                <span class="ml-1.5 text-[var(--muted)]">{{ t('common.online') }}</span>
              </p>
              <p>
                <span
                  class="tabular text-[24px] font-semibold"
                  :class="hall.devices.offline ? 'text-status-waiting' : ''"
                  >{{ hall.devices.offline }}</span
                >
                <span class="ml-1.5 text-[var(--muted)]">{{ t('common.offline') }}</span>
              </p>
            </div>
            <RouterLink
              :to="`/venues/${venueId}/settings?tab=devices`"
              class="mt-3 inline-block text-small font-medium text-azure underline-offset-4 hover:underline"
            >
              {{ t('settings.tabs.devices') }}
            </RouterLink>
          </section>
        </div>
      </div>
    </template>
  </div>
</template>
