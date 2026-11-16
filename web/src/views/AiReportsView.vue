<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { fieldErrors, toApiError } from '@/api/errors'
import { reportsApi, type AiReport, type ReportPeriod } from '@/api/reports'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import Modal from '@/components/ui/Modal.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import Select from '@/components/ui/Select.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { useVenueTime } from '@/composables/useVenueTime'
import { addDays, intlLocale, localDateISO } from '@/lib/time'
import { useUiStore } from '@/stores/ui'
import { useVenueStore } from '@/stores/venue'

/** AI reports (05 §3.11): list by period, a reader with the three blocks, generate now (≤ 5/day), print. */
const { t, locale } = useI18n()
const venues = useVenueStore()
const ui = useUiStore()
const { dateTime } = useVenueTime()

const period = ref<ReportPeriod>('daily')
const reports = ref<AiReport[]>([])
const selectedId = ref<number | null>(null)
const loading = ref(true)
const failed = ref(false)
const mobileReading = ref(false)

const venueId = computed(() => venues.current?.id ?? 0)
const venueOptions = computed(() => venues.venues.map((v) => ({ value: v.id, label: v.name })))
const selected = computed(() => reports.value.find((r) => r.id === selectedId.value) ?? null)

async function load(): Promise<void> {
  if (!venueId.value) return
  loading.value = true
  failed.value = false
  try {
    const res = await reportsApi.list(venueId.value, period.value)
    reports.value = res.data
    selectedId.value = res.data[0]?.id ?? null
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(async () => {
  await venues.load()
  await load()
})
watch([venueId, period], () => {
  mobileReading.value = false
  void load()
})

/** `YYYY-MM-DD` of the venue calendar → readable text (no time zone shift: it is already a local date). */
function day(iso: string, opts: Intl.DateTimeFormatOptions): string {
  const [y, m, d] = iso.split('-').map(Number)
  return new Intl.DateTimeFormat(intlLocale(locale.value), { timeZone: 'UTC', ...opts }).format(
    new Date(Date.UTC(y, m - 1, d)),
  )
}
function label(r: AiReport): string {
  return r.period_type === 'daily'
    ? day(r.period_start, { day: 'numeric', month: 'long', weekday: 'short' })
    : t('ai.weekLabel', {
        from: day(r.period_start, { day: 'numeric', month: 'short' }),
        to: day(r.period_end, { day: 'numeric', month: 'short' }),
      })
}
function longLabel(r: AiReport): string {
  return r.period_type === 'daily'
    ? day(r.period_start, { day: 'numeric', month: 'long', year: 'numeric', weekday: 'long' })
    : `${day(r.period_start, { day: 'numeric', month: 'long' })} – ${day(r.period_end, { day: 'numeric', month: 'long', year: 'numeric' })}`
}

const blocks = computed(() => {
  const s = selected.value?.structured
  return [
    { key: 'highlights', icon: 'sparkles', items: s?.highlights ?? [] },
    { key: 'problems', icon: 'alert', items: s?.problems ?? [] },
    { key: 'recommendations', icon: 'check', items: s?.recommendations ?? [] },
  ].filter((b) => b.items.length)
})

function print(): void {
  window.print()
}
function open(r: AiReport): void {
  selectedId.value = r.id
  mobileReading.value = true
}

/* ---- generate ---- */
const genOpen = ref(false)
const genType = ref<ReportPeriod>('daily')
const genDate = ref('')
const genBusy = ref(false)
const genError = ref('')

function defaultDate(type: ReportPeriod): string {
  const today = localDateISO(new Date(), venues.timezone)
  const yesterday = addDays(today, -1)
  if (type === 'daily') return yesterday
  // Monday of the previous full week
  const [y, m, d] = today.split('-').map(Number)
  const dow = (new Date(Date.UTC(y, m - 1, d)).getUTCDay() + 6) % 7 // Monday = 0
  return addDays(today, -dow - 7)
}
function openGenerate(): void {
  genType.value = period.value
  genDate.value = defaultDate(period.value)
  genError.value = ''
  genOpen.value = true
}
watch(genType, (ty) => (genDate.value = defaultDate(ty)))

async function generate(): Promise<void> {
  if (genBusy.value || !venueId.value) return
  genBusy.value = true
  genError.value = ''
  try {
    const report = await reportsApi.generate(venueId.value, genType.value, genDate.value)
    genOpen.value = false
    ui.toast(t('ai.generated'), 'success')
    if (genType.value !== period.value) period.value = genType.value
    else {
      reports.value = [report, ...reports.value.filter((r) => r.id !== report.id)].sort((a, b) =>
        b.period_start.localeCompare(a.period_start),
      )
      selectedId.value = report.id
      mobileReading.value = true
    }
  } catch (e) {
    const err = toApiError(e)
    genError.value =
      err.code === 'rate_limited'
        ? t('ai.limit')
        : (fieldErrors(err).period_start ?? err.message ?? t('errors.server_error'))
  } finally {
    genBusy.value = false
  }
}

const periodTabs = computed(() =>
  (['daily', 'weekly'] as ReportPeriod[]).map((p) => ({
    value: p,
    label: t(`ai.period.${p}`),
    testid: `ai-period-${p}`,
  })),
)
</script>

<template>
  <div class="mx-auto flex max-w-[1180px] flex-col gap-5 p-1 sm:p-2" data-testid="ai-reports-view">
    <PageHeader :title="t('ai.title')" :subtitle="t('ai.subtitle')">
      <Select
        v-if="venueOptions.length > 1"
        :model-value="venueId"
        :options="venueOptions"
        size="sm"
        class="w-48"
        :aria-label="t('common.venue')"
        testid="ai-venue"
        @update:model-value="(v) => venues.select(Number(v))"
      />
      <Button variant="primary" icon="sparkles" data-testid="ai-generate" @click="openGenerate">
        {{ t('ai.generate') }}
      </Button>
    </PageHeader>

    <ErrorState v-if="failed" @retry="load" />

    <div v-else class="grid items-start gap-5 lg:grid-cols-[300px_minmax(0,1fr)]">
      <!-- list -->
      <aside :class="mobileReading ? 'hidden lg:block' : ''" class="flex flex-col gap-3">
        <div
          class="grid grid-cols-2 gap-1 rounded-[var(--radius-control)] bg-[var(--surface-2)] p-1"
        >
          <button
            v-for="tab in periodTabs"
            :key="tab.value"
            type="button"
            :aria-pressed="period === tab.value"
            :data-testid="tab.testid"
            class="h-9 rounded-lg font-medium transition-colors"
            :class="period === tab.value ? 'bg-[var(--surface)] shadow-sm' : 'text-[var(--muted)]'"
            @click="period = tab.value"
          >
            {{ tab.label }}
          </button>
        </div>
        <div v-if="loading" class="flex flex-col gap-2">
          <Skeleton v-for="i in 5" :key="i" block height="52px" />
        </div>
        <p
          v-else-if="!reports.length"
          class="rounded-[var(--radius-panel)] border border-dashed border-[var(--line-strong)] p-4 text-body text-[var(--muted)]"
        >
          {{ t('ai.listEmpty') }}
        </p>
        <ul v-else class="flex flex-col gap-1.5" data-testid="ai-list">
          <li v-for="r in reports" :key="r.id">
            <button
              type="button"
              class="flex w-full items-center gap-3 rounded-[var(--radius-control)] px-3 py-2.5 text-left transition-colors"
              :class="
                r.id === selectedId
                  ? 'bg-[var(--surface)] shadow-[var(--shadow-soft)] ring-1 ring-[var(--line-strong)]'
                  : 'hover:bg-[var(--surface-2)]'
              "
              :aria-current="r.id === selectedId ? 'true' : undefined"
              :data-testid="`ai-report-${r.id}`"
              @click="open(r)"
            >
              <span class="min-w-0 flex-1">
                <span class="block truncate font-medium capitalize">{{ label(r) }}</span>
                <span class="block text-small text-[var(--muted)]">{{
                  dateTime(r.created_at)
                }}</span>
              </span>
              <Badge v-if="r.model === null" tone="neutral">{{ t('ai.template') }}</Badge>
            </button>
          </li>
        </ul>
      </aside>

      <!-- reader -->
      <section :class="!mobileReading ? 'hidden lg:block' : ''">
        <Button
          class="mb-3 lg:hidden"
          variant="ghost"
          size="sm"
          icon="chevronLeft"
          data-testid="ai-back"
          @click="mobileReading = false"
        >
          {{ t('common.back') }}
        </Button>
        <EmptyState
          v-if="!selected && !loading"
          :title="t('ai.emptyTitle')"
          :text="t('ai.emptyText')"
          icon="sparkles"
        >
          <Button variant="primary" icon="sparkles" @click="openGenerate">{{
            t('ai.generate')
          }}</Button>
        </EmptyState>
        <article
          v-else-if="selected"
          class="print-area hv-surface overflow-hidden"
          data-testid="ai-reader"
        >
          <header class="flex flex-wrap items-start gap-3 border-b border-[var(--line)] px-6 py-5">
            <div class="min-w-0 flex-1">
              <p class="text-small text-[var(--muted)]">
                {{ t(`ai.period.${selected.period_type}`) }} · {{ venues.current?.name }}
              </p>
              <h3
                class="text-[24px] leading-[30px] font-semibold tracking-[-0.02em] capitalize"
                data-testid="ai-reader-title"
              >
                {{ longLabel(selected) }}
              </h3>
            </div>
            <Button
              class="print:hidden"
              variant="ghost"
              size="sm"
              icon="download"
              data-testid="ai-print"
              @click="print"
            >
              {{ t('common.print') }}
            </Button>
          </header>

          <div class="flex flex-col gap-6 px-6 py-6">
            <section
              v-for="b in blocks"
              :key="b.key"
              :data-testid="`ai-block-${b.key}`"
              class="flex flex-col gap-3"
            >
              <h4 class="flex items-center gap-2.5 text-[16px] font-semibold">
                <span
                  class="grid size-7 place-items-center rounded-lg"
                  :class="
                    b.key === 'problems'
                      ? 'bg-red-500/12 text-red-600 dark:text-red-400'
                      : b.key === 'recommendations'
                        ? 'bg-green-500/12 text-green-700 dark:text-green-400'
                        : 'bg-blue-500/12 text-blue-600 dark:text-blue-300'
                  "
                >
                  <Icon :name="b.icon" :size="16" />
                </span>
                {{ t(`ai.${b.key}`) }}
              </h4>
              <ul class="flex max-w-[68ch] flex-col gap-2.5 pl-[38px]">
                <li v-for="(item, i) in b.items" :key="i" class="leading-6 text-[var(--ink-2)]">
                  {{ item }}
                </li>
              </ul>
            </section>
            <p
              v-if="!blocks.length"
              class="max-w-[68ch] leading-6 whitespace-pre-wrap text-[var(--ink-2)]"
              data-testid="ai-text"
            >
              {{ selected.text }}
            </p>
          </div>

          <footer
            class="flex flex-wrap items-center gap-x-4 gap-y-1 border-t border-[var(--line)] bg-[var(--surface-2)]/50 px-6 py-3 text-small text-[var(--muted)]"
          >
            <span>{{ t('ai.generatedAt', { when: dateTime(selected.created_at) }) }}</span>
            <span data-testid="ai-source">{{
              selected.model ? t('ai.byModel', { model: selected.model }) : t('ai.byTemplate')
            }}</span>
            <span class="print:hidden">{{ t('ai.disclaimer') }}</span>
          </footer>
        </article>
      </section>
    </div>

    <Modal
      :open="genOpen"
      :title="t('ai.generateTitle')"
      size="sm"
      testid="ai-generate-modal"
      @close="genOpen = false"
    >
      <form class="flex flex-col gap-4" novalidate @submit.prevent="generate">
        <p class="text-body text-[var(--ink-2)]">{{ t('ai.generateText') }}</p>
        <Select
          v-model="genType"
          :label="t('ai.periodType')"
          :options="[
            { value: 'daily', label: t('ai.period.daily') },
            { value: 'weekly', label: t('ai.period.weekly') },
          ]"
          testid="ai-gen-type"
        />
        <Input
          v-model="genDate"
          type="date"
          :label="genType === 'weekly' ? t('ai.weekOf') : t('ai.dayOf')"
          :hint="genType === 'weekly' ? t('ai.weekHint') : undefined"
          :error="genError"
          testid="ai-gen-date"
        />
        <button type="submit" class="sr-only" tabindex="-1">{{ t('ai.generate') }}</button>
      </form>
      <template #footer>
        <Button variant="ghost" @click="genOpen = false">{{ t('common.cancel') }}</Button>
        <Button variant="primary" :loading="genBusy" data-testid="ai-gen-submit" @click="generate">
          {{ t('ai.generate') }}
        </Button>
      </template>
    </Modal>
  </div>
</template>

<style>
@media print {
  body * {
    visibility: hidden;
  }
  .print-area,
  .print-area * {
    visibility: visible;
  }
  .print-area {
    position: absolute;
    inset: 0 auto auto 0;
    width: 100%;
    border: 0;
    box-shadow: none;
  }
}
</style>
