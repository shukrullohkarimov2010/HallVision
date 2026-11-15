<script setup lang="ts">
import { useDebounceFn, useVirtualList } from '@vueuse/core'
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { eventsApi } from '@/api/clips'
import type { EventSource, EventType, HallEvent, Table } from '@/api/types'
import { EVENT_TYPES } from '@/api/types'
import { tablesApi } from '@/api/venues'
import ClipModal from '@/components/events/ClipModal.vue'
import StatusBadge from '@/components/hall/StatusBadge.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Icon from '@/components/ui/Icon.vue'
import Select from '@/components/ui/Select.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import Switch from '@/components/ui/Switch.vue'
import { usePermissions } from '@/composables/usePermissions'
import { useVenueTime } from '@/composables/useVenueTime'
import { endOfLocalDay, startOfLocalDay } from '@/lib/time'
import { useOrgStore } from '@/stores/org'
import { useVenueStore } from '@/stores/venue'

/** Event feed with clips (05 §3.5): filters, windowed list, clip viewer. */
const { t } = useI18n()
const route = useRoute()
const venues = useVenueStore()
const org = useOrgStore()
const { can } = usePermissions()
const { dateTime, zone } = useVenueTime()

const venueId = computed(() => Number(route.params.id))
const PER_PAGE = 50
const ROW = 64

const filters = reactive({
  types: [] as EventType[],
  tableId: null as number | null,
  source: '' as '' | EventSource,
  from: '',
  to: '',
  withClip: false,
})
const items = ref<HallEvent[]>([])
const page = ref(0)
const lastPage = ref(1)
const total = ref(0)
const loading = ref(false)
const error = ref(false)
const tables = ref<Table[]>([])
const selected = ref<HallEvent | null>(null)
let generation = 0

const clipsAvailable = computed(() => can('clips.view', venueId.value) && org.feature('clips'))
const hasMore = computed(() => page.value < lastPage.value)

const typeOptions = computed(() =>
  EVENT_TYPES.map((v) => ({ value: v, label: t(`events.type.${v}`) })),
)
const tableOptions = computed(() => [
  { value: null as number | null, label: t('events.allTables') },
  ...tables.value.map((x) => ({ value: x.id as number | null, label: x.number })),
])
const sourceOptions = computed(() => [
  { value: '' as '' | EventSource, label: t('events.allSources') },
  ...(['ai', 'manual', 'app', 'system'] as EventSource[]).map((v) => ({
    value: v as '' | EventSource,
    label: t(`events.source.${v}`),
  })),
])
const activeFilters = computed(
  () =>
    filters.types.length +
    (filters.tableId ? 1 : 0) +
    (filters.source ? 1 : 0) +
    (filters.from ? 1 : 0) +
    (filters.to ? 1 : 0) +
    (filters.withClip ? 1 : 0),
)

function params(next: number): Record<string, unknown> {
  const p: Record<string, unknown> = { page: next, per_page: PER_PAGE }
  if (filters.types.length) p.type = filters.types
  if (filters.tableId) p.table_id = filters.tableId
  if (filters.source) p.source = filters.source
  if (filters.from) p.from = startOfLocalDay(filters.from, zone.value).toISOString()
  if (filters.to) p.to = endOfLocalDay(filters.to, zone.value).toISOString()
  if (filters.withClip) p.with_clip = 1
  return p
}

async function loadPage(next: number): Promise<void> {
  const mine = ++generation
  loading.value = true
  error.value = false
  try {
    const res = await eventsApi.list(venueId.value, params(next))
    if (mine !== generation) return
    items.value = next === 1 ? res.data : [...items.value, ...res.data]
    page.value = res.meta.page
    lastPage.value = res.meta.last_page
    total.value = res.meta.total
  } catch {
    if (mine === generation) error.value = true
  } finally {
    if (mine === generation) loading.value = false
  }
}

const reload = useDebounceFn(() => loadPage(1), 150)
watch(filters, () => void reload(), { deep: true })
watch(venueId, async () => {
  filters.tableId = null
  await Promise.all([loadTables(), loadPage(1)])
})

async function loadTables(): Promise<void> {
  try {
    tables.value = await tablesApi.list(venueId.value)
  } catch {
    tables.value = []
  }
}

onMounted(() => {
  void venues.load()
  void loadTables()
  void loadPage(1)
})

const { list, containerProps, wrapperProps } = useVirtualList(items, {
  itemHeight: ROW,
  overscan: 8,
})
watch(list, (rows) => {
  const last = rows[rows.length - 1]
  if (last && hasMore.value && !loading.value && last.index >= items.value.length - 12)
    void loadPage(page.value + 1)
})

function resetFilters(): void {
  filters.types = []
  filters.tableId = null
  filters.source = ''
  filters.from = ''
  filters.to = ''
  filters.withClip = false
}
function toggleType(type: EventType): void {
  filters.types = filters.types.includes(type)
    ? filters.types.filter((x) => x !== type)
    : [...filters.types, type]
}

function tone(e: HallEvent): 'danger' | 'success' | 'warning' | 'info' | 'neutral' | 'violet' {
  if (e.type === 'table.wait_exceeded' || e.type.endsWith('.offline') || e.type === 'table.unknown')
    return 'danger'
  if (e.type === 'table.long_stay' || e.type === 'table.cleaning_started') return 'warning'
  if (e.type === 'table.cleaned' || e.type.endsWith('.online') || e.type === 'table.recovered')
    return 'success'
  if (e.type === 'table.seated' || e.type === 'table.service_started') return 'info'
  return 'neutral'
}
function detail(e: HallEvent): string {
  const p = e.payload ?? {}
  const text = p.camera_name ?? p.device_name ?? p.message ?? p.reason ?? p.ack_action
  return typeof text === 'string' ? text : ''
}
function confidence(e: HallEvent): string | null {
  if (e.confidence === null || e.confidence === undefined) return null
  const n = Number(e.confidence)
  return Number.isFinite(n) ? `${Math.round(n * 100)}%` : null
}
function open(e: HallEvent): void {
  if (e.clip && clipsAvailable.value) selected.value = e
}
function onDeleted(clipId: number): void {
  items.value = items.value.map((e) => (e.clip?.id === clipId ? { ...e, clip: null } : e))
}
</script>

<template>
  <div
    class="mx-auto flex max-w-[1180px] flex-col gap-4 p-4 sm:p-6 lg:p-8"
    data-testid="events-view"
  >
    <header class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h2 class="text-[22px] leading-[30px] font-semibold tracking-[-0.01em]">
          {{ t('events.title') }}
        </h2>
        <p class="text-[var(--muted)]">{{ t('events.subtitle') }}</p>
      </div>
      <p class="tabular text-body text-[var(--muted)]" aria-live="polite">
        {{ t('events.total', { n: total }) }}
      </p>
    </header>

    <section
      class="hv-surface flex flex-wrap items-end gap-3 p-3"
      :aria-label="t('common.filters')"
    >
      <details class="relative" data-testid="events-filter-types">
        <summary
          class="flex h-8 cursor-pointer list-none items-center gap-2 rounded-[var(--radius-control)] border border-[var(--line-strong)] bg-[var(--surface)] px-3 text-small font-medium select-none"
        >
          <Icon name="filter" :size="14" />
          {{ t('events.typeFilter') }}
          <Badge v-if="filters.types.length" tone="warning">{{ filters.types.length }}</Badge>
        </summary>
        <div
          class="hv-surface absolute top-10 left-0 z-20 max-h-80 w-64 overflow-y-auto p-2 shadow-xl"
        >
          <label
            v-for="o in typeOptions"
            :key="o.value"
            class="flex cursor-pointer items-center gap-2 rounded-lg px-2 py-1.5 hover:bg-[var(--surface-2)]"
          >
            <input
              type="checkbox"
              class="size-4 accent-[var(--focus)]"
              :checked="filters.types.includes(o.value)"
              :data-testid="`events-type-${o.value}`"
              @change="toggleType(o.value)"
            />
            {{ o.label }}
          </label>
        </div>
      </details>
      <Select
        v-model="filters.tableId"
        :options="tableOptions"
        size="sm"
        class="w-36"
        :aria-label="t('events.table')"
        testid="events-table"
      />
      <Select
        v-model="filters.source"
        :options="sourceOptions"
        size="sm"
        class="w-40"
        :aria-label="t('events.sourceLabel')"
        testid="events-source"
      />
      <label class="flex flex-col gap-1 text-small text-[var(--muted)]">
        {{ t('events.from') }}
        <input
          v-model="filters.from"
          type="date"
          class="h-8 rounded-[var(--radius-control)] border border-[var(--line-strong)] bg-[var(--surface)] px-2 text-small text-[var(--ink)]"
          data-testid="events-from"
        />
      </label>
      <label class="flex flex-col gap-1 text-small text-[var(--muted)]">
        {{ t('events.to') }}
        <input
          v-model="filters.to"
          type="date"
          class="h-8 rounded-[var(--radius-control)] border border-[var(--line-strong)] bg-[var(--surface)] px-2 text-small text-[var(--ink)]"
          data-testid="events-to"
        />
      </label>
      <Switch
        v-if="clipsAvailable"
        v-model="filters.withClip"
        :label="t('events.onlyClips')"
        testid="events-with-clip"
        class="h-8 items-center"
      />
      <Button
        v-if="activeFilters"
        variant="ghost"
        size="sm"
        data-testid="events-reset"
        @click="resetFilters"
      >
        {{ t('common.reset') }}
      </Button>
    </section>

    <ErrorState v-if="error" @retry="loadPage(1)" />

    <div v-else-if="loading && !items.length" class="hv-surface flex flex-col gap-3 p-4">
      <Skeleton v-for="i in 6" :key="i" block height="40px" />
    </div>

    <EmptyState
      v-else-if="!items.length"
      :title="t('events.emptyTitle')"
      :text="activeFilters ? t('events.emptyFiltered') : t('events.emptyText')"
      icon="events"
    >
      <Button v-if="activeFilters" @click="resetFilters">{{ t('common.reset') }}</Button>
    </EmptyState>

    <div v-else class="hv-surface overflow-hidden" data-testid="events-list">
      <div
        class="hidden grid-cols-[132px_190px_64px_minmax(0,1fr)_92px_56px_32px] gap-3 border-b border-[var(--line)] bg-[var(--surface-2)]/60 px-4 py-2 text-small font-medium text-[var(--muted)] md:grid"
        role="row"
      >
        <span>{{ t('events.cols.time') }}</span>
        <span>{{ t('events.cols.type') }}</span>
        <span>{{ t('events.cols.table') }}</span>
        <span>{{ t('events.cols.details') }}</span>
        <span>{{ t('events.cols.source') }}</span>
        <span>{{ t('events.cols.confidence') }}</span>
        <span class="sr-only">{{ t('events.cols.clip') }}</span>
      </div>
      <div
        v-bind="containerProps"
        class="max-h-[calc(100dvh-340px)] min-h-[320px] overflow-y-auto"
        :style="{ height: `${Math.min(items.length, 12) * ROW}px` }"
      >
        <div v-bind="wrapperProps" role="list">
          <component
            :is="row.data.clip && clipsAvailable ? 'button' : 'div'"
            v-for="row in list"
            :key="row.data.id"
            :type="row.data.clip && clipsAvailable ? 'button' : undefined"
            role="listitem"
            class="grid w-full grid-cols-[minmax(0,1fr)_auto] items-center gap-x-3 gap-y-1 border-b border-[var(--line)] px-4 text-left md:grid-cols-[132px_190px_64px_minmax(0,1fr)_92px_56px_32px]"
            :class="
              row.data.clip && clipsAvailable ? 'cursor-pointer hover:bg-[var(--surface-2)]' : ''
            "
            :style="{ height: `${ROW}px` }"
            data-testid="events-row"
            :data-event-type="row.data.type"
            @click="open(row.data)"
          >
            <span class="tabular truncate text-small text-[var(--ink-2)] md:text-body">
              {{ dateTime(row.data.occurred_at) }}
            </span>
            <span class="justify-self-end md:justify-self-start">
              <Badge :tone="tone(row.data)">{{ t(`events.type.${row.data.type}`) }}</Badge>
            </span>
            <span class="tabular font-semibold">
              {{ row.data.table_number ?? '—' }}
            </span>
            <span class="flex min-w-0 items-center gap-1.5 justify-self-end md:justify-self-start">
              <template v-if="row.data.from_status && row.data.to_status">
                <StatusBadge :status="row.data.from_status" size="sm" :solid="false" />
                <Icon name="chevronRight" :size="14" class="shrink-0 text-[var(--muted)]" />
                <StatusBadge :status="row.data.to_status" size="sm" />
              </template>
              <span v-else class="truncate text-body text-[var(--ink-2)]">{{
                detail(row.data)
              }}</span>
            </span>
            <span class="hidden text-small text-[var(--muted)] md:inline">
              {{ t(`events.source.${row.data.source}`) }}
              <template v-if="row.data.user"> · {{ row.data.user.name }}</template>
            </span>
            <span class="tabular hidden text-small text-[var(--muted)] md:inline">
              {{ confidence(row.data) ?? '' }}
            </span>
            <span class="hidden justify-self-end md:inline">
              <Icon
                v-if="row.data.clip"
                name="video"
                :size="18"
                class="text-azure"
                :aria-label="t('events.cols.clip')"
              />
            </span>
          </component>
        </div>
      </div>
      <div class="flex items-center justify-between gap-3 px-4 py-2 text-small text-[var(--muted)]">
        <span class="tabular">{{ t('events.shown', { n: items.length, total }) }}</span>
        <Button
          v-if="hasMore"
          size="sm"
          :loading="loading"
          data-testid="events-more"
          @click="loadPage(page + 1)"
        >
          {{ t('common.more') }}
        </Button>
      </div>
    </div>

    <ClipModal
      :event="selected"
      :can-delete="can('clips.view', venueId)"
      @close="selected = null"
      @deleted="onDeleted"
    />
  </div>
</template>
