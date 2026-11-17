<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute } from 'vue-router'
import type { Table, TableStatus, Zone } from '@/api/types'
import { zonesApi } from '@/api/venues'
import AlertBanner from '@/components/hall/AlertBanner.vue'
import CameraView from '@/components/hall/CameraView.vue'
import ConnectionIndicator from '@/components/hall/ConnectionIndicator.vue'
import FloorPlan from '@/components/hall/FloorPlan.vue'
import HallSummaryBar from '@/components/hall/HallSummaryBar.vue'
import StatusLegend from '@/components/hall/StatusLegend.vue'
import TableCard from '@/components/hall/TableCard.vue'
import TableDrawer from '@/components/hall/TableDrawer.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Select from '@/components/ui/Select.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { useClock } from '@/composables/useClock'
import { usePermissions } from '@/composables/usePermissions'
import { useVenueRealtime } from '@/composables/useVenueRealtime'
import { useHallStore } from '@/stores/hall'
import { useVenueStore } from '@/stores/venue'

/** Live hall map of a venue (05 §3.3): plan or list, zone filter, summary, alerts, table drawer. */
const { t } = useI18n()
const route = useRoute()
const hall = useHallStore()
const venues = useVenueStore()
const { can } = usePermissions()
const { now } = useClock()

const venueId = computed(() => Number(route.params.id))
const { reload } = useVenueRealtime(venueId, { alerts: can('rules.manage', venueId.value) })

const VIEW_KEY = 'hv_hall_view'
type HallMode = 'plan' | 'list' | 'camera'
/** The camera picture shows the hall itself, so it is limited to those who manage the venue's devices. */
const cameraAllowed = computed(() => can('venue.devices', venueId.value))
const modes = computed<HallMode[]>(() =>
  cameraAllowed.value ? ['plan', 'list', 'camera'] : ['plan', 'list'],
)
const view = ref<HallMode>(
  (() => {
    try {
      const v = localStorage.getItem(VIEW_KEY)
      return v === 'list' || v === 'camera' ? v : 'plan'
    } catch {
      return 'plan'
    }
  })(),
)
if (view.value === 'camera' && !cameraAllowed.value) view.value = 'plan'
function setView(v: HallMode): void {
  view.value = v
  try {
    localStorage.setItem(VIEW_KEY, v)
  } catch {
    /* storage unavailable */
  }
}

const zones = ref<Zone[]>([])
const zoneId = ref<number | null>(null)
const statusFilter = ref<TableStatus | null>(null)
const selectedId = ref<number | null>(null)

onMounted(async () => {
  void venues.load()
  try {
    zones.value = await zonesApi.list(venueId.value)
  } catch {
    zones.value = []
  }
})

const zoneOptions = computed(() => [
  { value: null as number | null, label: t('hall.allZones') },
  ...zones.value.map((z) => ({ value: z.id as number | null, label: z.name })),
])
const zoneName = (z: number | null): string | null =>
  zones.value.find((x) => x.id === z)?.name ?? null

const visible = computed<Table[]>(() =>
  hall.active.filter((tb) => zoneId.value === null || tb.zone_id === zoneId.value),
)
const listItems = computed(() =>
  hall
    .sortedByPriority(visible.value)
    .filter((tb) => statusFilter.value === null || tb.status === statusFilter.value),
)

function toggleStatus(s: TableStatus): void {
  statusFilter.value = statusFilter.value === s ? null : s
}
</script>

<template>
  <div class="mx-auto flex max-w-[1280px] flex-col gap-4 p-4 sm:p-6 lg:p-8" data-testid="hall-view">
    <header class="flex flex-wrap items-center gap-3">
      <div class="mr-auto min-w-0">
        <h2 class="truncate text-[22px] leading-[30px] font-semibold tracking-[-0.01em]">
          {{ venues.byId(venueId)?.name ?? t('nav.hall') }}
        </h2>
        <ConnectionIndicator />
      </div>

      <Select
        v-model="zoneId"
        :options="zoneOptions"
        size="sm"
        class="w-40"
        :aria-label="t('hall.zone')"
        testid="hall-zone"
      />
      <div
        role="radiogroup"
        :aria-label="t('hall.plan')"
        class="inline-flex rounded-[var(--radius-control)] border border-[var(--line)] bg-[var(--surface)] p-0.5 text-small"
      >
        <button
          v-for="v in modes"
          :key="v"
          type="button"
          role="radio"
          :aria-checked="view === v"
          class="rounded-[8px] px-3 py-1 font-medium transition-colors"
          :class="
            view === v
              ? 'bg-[var(--ink)] text-[var(--bg)]'
              : 'text-[var(--ink-2)] hover:bg-[var(--surface-2)]'
          "
          :data-testid="`hall-view-${v}`"
          @click="setView(v)"
        >
          {{ t(`hall.${v}`) }}
        </button>
      </div>
      <RouterLink
        v-if="can('hallscreen.view', venueId)"
        :to="`/hall/${venueId}`"
        class="inline-flex h-8 items-center gap-2 rounded-[var(--radius-control)] border border-[var(--line-strong)] bg-[var(--surface)] px-3 text-small font-medium hover:bg-[var(--surface-2)]"
        data-testid="open-hall-screen"
      >
        {{ t('nav.hallScreen') }}
      </RouterLink>
    </header>

    <AlertBanner :now="now" @open="selectedId = $event" />

    <ErrorState v-if="hall.error && !hall.loaded" @retry="reload" />

    <div v-else-if="!hall.loaded" class="grid gap-3">
      <Skeleton block height="56px" />
      <Skeleton block height="420px" />
    </div>

    <EmptyState
      v-else-if="!hall.active.length"
      :title="t('hall.emptyTables')"
      :text="t('hall.emptyTablesText')"
      icon="floor"
    >
      <RouterLink v-if="can('setup.access', venueId)" :to="`/venues/${venueId}/setup?step=3`">
        <Button variant="primary">{{ t('hall.toSetup') }}</Button>
      </RouterLink>
    </EmptyState>

    <template v-else>
      <HallSummaryBar :now="now" @filter="toggleStatus" />
      <p
        v-if="hall.devices.offline"
        class="rounded-lg bg-brand/10 px-3 py-2 text-body text-amber-800 dark:text-amber-300"
        role="status"
      >
        {{ t('hall.devicesOffline', { n: hall.devices.offline }) }}
      </p>

      <section
        v-if="view === 'plan'"
        class="hv-surface hv-grid overflow-hidden p-2 sm:p-4"
        :aria-label="t('hall.plan')"
      >
        <FloorPlan
          :tables="visible"
          :now="now"
          :selected-id="selectedId"
          :highlight="statusFilter"
          @select="selectedId = $event.id"
        />
      </section>
      <CameraView
        v-else-if="view === 'camera'"
        :venue-id="venueId"
        :tables="hall.active"
        :selected-id="selectedId"
        @select="selectedId = $event.id"
      />
      <section
        v-else
        class="grid gap-2.5 md:grid-cols-2 xl:grid-cols-3"
        :aria-label="t('hall.list')"
      >
        <TableCard
          v-for="tb in listItems"
          :key="tb.id"
          :table="tb"
          :now="now"
          :zone-name="zoneName(tb.zone_id)"
          :selected="tb.id === selectedId"
          @select="selectedId = $event.id"
        />
        <p v-if="!listItems.length" class="col-span-full py-8 text-center text-[var(--muted)]">
          {{ t('hall.noMatches') }}
        </p>
      </section>

      <StatusLegend />
    </template>

    <TableDrawer :table-id="selectedId" :venue-id="venueId" :now="now" @close="selectedId = null" />
  </div>
</template>
