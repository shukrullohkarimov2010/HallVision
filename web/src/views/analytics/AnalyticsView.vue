<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import {
  analyticsApi,
  EXPORT_TYPES,
  type AnalyticsParams,
  type ExportType,
  type Granularity,
} from '@/api/analytics'
import type { Zone } from '@/api/types'
import { zonesApi } from '@/api/venues'
import FlowSection from '@/components/analytics/FlowSection.vue'
import ForecastSection from '@/components/analytics/ForecastSection.vue'
import OccupancySection from '@/components/analytics/OccupancySection.vue'
import TurnoverSection from '@/components/analytics/TurnoverSection.vue'
import WaitersSection from '@/components/analytics/WaitersSection.vue'
import WaitingSection from '@/components/analytics/WaitingSection.vue'
import PlanUpsellScreen from '@/components/PlanUpsellScreen.vue'
import Button from '@/components/ui/Button.vue'
import Modal from '@/components/ui/Modal.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import Select from '@/components/ui/Select.vue'
import Tabs from '@/components/ui/Tabs.vue'
import { usePermissions } from '@/composables/usePermissions'
import {
  allowedGranularities,
  defaultGranularity,
  earliestFrom,
  presetRange,
  RANGE_PRESETS,
  type RangePreset,
} from '@/lib/analyticsRange'
import { localDateISO } from '@/lib/time'
import { useOrgStore } from '@/stores/org'
import { useUiStore } from '@/stores/ui'
import { useVenueStore } from '@/stores/venue'

/** Analytics (05 section 3.4): toolbar (range, granularity, zone, export) and one tab per section. */
type Section = 'occupancy' | 'waiting' | 'turnover' | 'flow' | 'waiters' | 'forecast'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const venues = useVenueStore()
const org = useOrgStore()
const ui = useUiStore()
const { can } = usePermissions()

const venueId = computed(() => Number(route.params.id))
const tz = computed(() => venues.byId(venueId.value)?.timezone ?? venues.timezone)

/** A host sees only occupancy and forecast; waiters KPI needs `analytics.waiters` or `analytics.personal`. */
const sections = computed<Section[]>(() => {
  const full = can('analytics.view', venueId.value)
  const list: Section[] = ['occupancy']
  if (full) list.push('waiting', 'turnover', 'flow')
  if (can('analytics.waiters', venueId.value) || can('analytics.personal', venueId.value))
    list.push('waiters')
  list.push('forecast')
  return list
})
const section = computed<Section>(() => {
  const s = route.params.section as Section | undefined
  return s && sections.value.includes(s) ? s : 'occupancy'
})
const tabs = computed(() =>
  sections.value.map((s) => ({
    value: s,
    label: t(`analytics.sections.${s}`),
    testid: `analytics-tab-${s}`,
  })),
)
const tab = computed({
  get: () => section.value,
  set: (s: Section) => void router.push(`/venues/${venueId.value}/analytics/${s}`),
})
const missingFeature = computed(() => {
  if (section.value === 'forecast' && !org.feature('forecast')) return 'forecast' as const
  if (section.value === 'waiters' && !org.feature('waiter_kpi')) return 'waiter_kpi' as const
  return null
})

/* ---------- toolbar state ---------- */
const preset = ref<RangePreset>('7d')
const initial = presetRange('7d', new Date(), tz.value)
const from = ref(initial.from)
const to = ref(initial.to)
const granularity = ref<Granularity>(defaultGranularity(initial))
const zoneId = ref<number | null>(null)
const zones = ref<Zone[]>([])

const today = computed(() => localDateISO(new Date(), tz.value))
const minDate = computed(() => earliestFrom(org.limits.history_days, new Date(), tz.value))

function pickPreset(p: RangePreset): void {
  preset.value = p
  if (p === 'custom') return
  const r = presetRange(p, new Date(), tz.value)
  from.value = r.from
  to.value = r.to
  granularity.value = defaultGranularity(r)
}
function onDateChange(): void {
  preset.value = 'custom'
  if (to.value < from.value) to.value = from.value
}
const allowed = computed(() => allowedGranularities({ from: from.value, to: to.value }))
watch([from, to], () => {
  if (!allowed.value.includes(granularity.value))
    granularity.value = defaultGranularity({ from: from.value, to: to.value })
})
watch(tz, () => pickPreset(preset.value === 'custom' ? '7d' : preset.value))

const params = computed<AnalyticsParams>(() => ({
  venue_id: venueId.value,
  from: from.value,
  to: to.value,
  granularity: granularity.value,
  ...(zoneId.value ? { zone_id: zoneId.value } : {}),
}))

const presetOptions = computed(() =>
  RANGE_PRESETS.map((p) => ({ value: p, label: t(`analytics.range.${p}`) })),
)
const granularityOptions = computed(() =>
  allowed.value.map((g) => ({ value: g, label: t(`analytics.granularity.${g}`) })),
)
const zoneOptions = computed(() => [
  { value: null as number | null, label: t('analytics.zone.all') },
  ...zones.value.map((z) => ({ value: z.id as number | null, label: z.name })),
])

async function loadZones(): Promise<void> {
  zoneId.value = null
  try {
    zones.value = await zonesApi.list(venueId.value)
  } catch {
    zones.value = []
  }
}
onMounted(() => {
  void venues.load()
  void org.load()
  void loadZones()
})
watch(venueId, () => void loadZones())

/* ---------- export ---------- */
const exportOpen = ref(false)
const exportType = ref<ExportType>('occupancy')
const exportFormat = ref<'csv' | 'xlsx'>('csv')
const exporting = ref(false)
const exportTypeOptions = computed(() =>
  EXPORT_TYPES.map((v) => ({ value: v, label: t(`analytics.export.types.${v}`) })),
)
const exportFormatOptions = [
  { value: 'csv' as const, label: 'CSV' },
  { value: 'xlsx' as const, label: 'XLSX' },
]

async function runExport(): Promise<void> {
  exporting.value = true
  try {
    const { blob, filename } = await analyticsApi.export({
      venue_id: venueId.value,
      type: exportType.value,
      format: exportFormat.value,
      from: from.value,
      to: to.value,
    })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = filename
    document.body.appendChild(a)
    a.click()
    a.remove()
    setTimeout(() => URL.revokeObjectURL(url), 10_000)
    exportOpen.value = false
    ui.toast(t('analytics.export.done'), 'success')
  } catch {
    ui.toast(t('analytics.export.error'), 'error')
  } finally {
    exporting.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-5" data-testid="analytics-page">
    <PageHeader :title="t('nav.analytics')" :subtitle="venues.byId(venueId)?.name">
      <Button
        v-if="can('analytics.view', venueId)"
        icon="download"
        data-testid="analytics-export"
        @click="exportOpen = true"
      >
        {{ t('analytics.export.button') }}
      </Button>
    </PageHeader>

    <div class="hv-surface flex flex-wrap items-end gap-3 p-4" data-testid="analytics-toolbar">
      <div
        role="group"
        :aria-label="t('analytics.range.label')"
        class="flex flex-wrap gap-1 rounded-[var(--radius-control)] bg-[var(--surface-2)] p-1"
      >
        <button
          v-for="o in presetOptions"
          :key="o.value"
          type="button"
          class="h-9 rounded-lg px-3 text-body font-medium transition-colors"
          :class="
            preset === o.value
              ? 'bg-[var(--surface)] text-[var(--ink)] shadow-sm'
              : 'text-[var(--muted)] hover:text-[var(--ink)]'
          "
          :aria-pressed="preset === o.value"
          :data-testid="`range-${o.value}`"
          @click="pickPreset(o.value)"
        >
          {{ o.label }}
        </button>
      </div>
      <template v-if="preset === 'custom'">
        <label class="flex flex-col gap-1.5 text-small font-medium text-[var(--ink-2)]">
          {{ t('analytics.range.from') }}
          <input
            v-model="from"
            type="date"
            :min="minDate"
            :max="today"
            class="h-11 rounded-[var(--radius-control)] border border-[var(--line-strong)] bg-[var(--surface)] px-3 text-body text-[var(--ink)]"
            data-testid="range-from"
            @change="onDateChange"
          />
        </label>
        <label class="flex flex-col gap-1.5 text-small font-medium text-[var(--ink-2)]">
          {{ t('analytics.range.to') }}
          <input
            v-model="to"
            type="date"
            :min="from"
            :max="today"
            class="h-11 rounded-[var(--radius-control)] border border-[var(--line-strong)] bg-[var(--surface)] px-3 text-body text-[var(--ink)]"
            data-testid="range-to"
            @change="onDateChange"
          />
        </label>
      </template>
      <Select
        v-model="granularity"
        :label="t('analytics.granularity.label')"
        :options="granularityOptions"
        testid="analytics-granularity"
      />
      <Select
        v-if="zones.length"
        v-model="zoneId"
        :label="t('analytics.zone.label')"
        :options="zoneOptions"
        testid="analytics-zone"
      />
    </div>

    <Tabs v-model="tab" :tabs="tabs" :label="t('nav.analytics')" />

    <PlanUpsellScreen v-if="missingFeature" :feature="missingFeature" />
    <template v-else>
      <OccupancySection v-if="section === 'occupancy'" :params="params" :tz="tz" />
      <WaitingSection v-else-if="section === 'waiting'" :params="params" :tz="tz" />
      <TurnoverSection v-else-if="section === 'turnover'" :params="params" />
      <FlowSection v-else-if="section === 'flow'" :params="params" :tz="tz" />
      <WaitersSection v-else-if="section === 'waiters'" :params="params" />
      <ForecastSection v-else :params="params" :tz="tz" />
    </template>

    <Modal
      :open="exportOpen"
      :title="t('analytics.export.title')"
      testid="analytics-export-modal"
      @close="exportOpen = false"
    >
      <div class="flex flex-col gap-4">
        <p class="text-[var(--muted)]">
          {{ t('analytics.export.period', { from, to }) }}
        </p>
        <Select
          v-model="exportType"
          :label="t('analytics.export.type')"
          :options="exportTypeOptions"
          testid="export-type"
        />
        <Select
          v-model="exportFormat"
          :label="t('analytics.export.format')"
          :options="exportFormatOptions"
          testid="export-format"
        />
        <div class="flex justify-end gap-2">
          <Button @click="exportOpen = false">{{ t('common.cancel') }}</Button>
          <Button
            variant="primary"
            icon="download"
            :loading="exporting"
            data-testid="export-download"
            @click="runExport"
          >
            {{ t('analytics.export.download') }}
          </Button>
        </div>
      </div>
    </Modal>
  </div>
</template>
