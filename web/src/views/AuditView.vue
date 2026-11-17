<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { auditApi } from '@/api/audit'
import type { AuditLog } from '@/api/types'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Icon from '@/components/ui/Icon.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import Select from '@/components/ui/Select.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { useVenueTime } from '@/composables/useVenueTime'
import { endOfLocalDay, startOfLocalDay } from '@/lib/time'
import { useVenueStore } from '@/stores/venue'

/** Audit log (05 §2, owner only): who changed what, with before/after values. */
const { t, te } = useI18n()
const { dateTime, zone } = useVenueTime()
const venues = useVenueStore()

/** Actions written by the backend (`Audit::log`), grouped for the filter. */
const ACTIONS = [
  'admin.impersonate',
  'team.role_changed',
  'team.removed',
  'invitation.created',
  'invitation.accepted',
  'venue.settings_updated',
  'venue.privacy_updated',
  'venue.created',
  'venue.updated',
  'venue.deleted',
  'notification_rule.created',
  'notification_rule.updated',
  'notification_rule.deleted',
  'shift.started',
  'shift.ended',
  'shift.assignments_updated',
  'table.status_changed',
  'table.layout_updated',
  'camera.created',
  'camera.updated',
  'camera.deleted',
  'camera.rois_updated',
  'edge_device.created',
  'edge_device.deleted',
  'clip.accessed',
  'clip.deleted',
  'organization.updated',
]

const filters = reactive({ action: '', from: '', to: '' })
const rows = ref<AuditLog[]>([])
const page = ref(1)
const lastPage = ref(1)
const total = ref(0)
const loading = ref(true)
const failed = ref(false)
const open = ref<Set<number>>(new Set())

const actionOptions = computed(() => [
  { value: '', label: t('audit.allActions') },
  ...ACTIONS.map((a) => ({ value: a, label: actionLabel(a) })),
])

function actionLabel(a: string): string {
  return te(`audit.action.${a}`) ? t(`audit.action.${a}`) : a
}

async function load(p = 1): Promise<void> {
  loading.value = true
  failed.value = false
  try {
    const res = await auditApi.list({
      action: filters.action || undefined,
      // calendar days of the venue zone → UTC instants (the API reads bare dates as UTC)
      from: filters.from ? startOfLocalDay(filters.from, zone.value).toISOString() : undefined,
      to: filters.to ? endOfLocalDay(filters.to, zone.value).toISOString() : undefined,
      page: p,
    })
    rows.value = res.data
    page.value = res.meta.page
    lastPage.value = res.meta.last_page
    total.value = res.meta.total
    open.value = new Set()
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
watch(filters, () => void load(1))

const active = computed(() => !!(filters.action || filters.from || filters.to))
function reset(): void {
  filters.action = ''
  filters.from = ''
  filters.to = ''
}
function toggle(id: number): void {
  const next = new Set(open.value)
  if (next.has(id)) next.delete(id)
  else next.add(id)
  open.value = next
}

function subject(l: AuditLog): string {
  const type = l.subject_type.split('\\').pop() ?? l.subject_type
  return l.subject_id ? `${type} #${l.subject_id}` : type
}

/** Changed keys with before → after, so a long JSON blob becomes a short readable list. */
function changes(l: AuditLog): { key: string; before: string; after: string }[] {
  const keys = new Set([...Object.keys(l.before ?? {}), ...Object.keys(l.after ?? {})])
  const fmt = (v: unknown) =>
    v === undefined ? '—' : typeof v === 'object' ? JSON.stringify(v) : String(v)
  return [...keys].map((key) => ({ key, before: fmt(l.before?.[key]), after: fmt(l.after?.[key]) }))
}
const isImpersonation = (l: AuditLog) => l.action === 'admin.impersonate'
</script>

<template>
  <div class="mx-auto flex max-w-[1180px] flex-col gap-4 p-1 sm:p-2" data-testid="audit-view">
    <PageHeader :title="t('audit.title')" :subtitle="t('audit.subtitle')">
      <p class="tabular text-body text-[var(--muted)]" aria-live="polite">
        {{ t('events.total', { n: total }) }}
      </p>
    </PageHeader>

    <section
      class="hv-surface flex flex-wrap items-end gap-3 p-3"
      :aria-label="t('common.filters')"
    >
      <Select
        v-model="filters.action"
        :options="actionOptions"
        size="sm"
        class="w-60"
        :aria-label="t('audit.action.label')"
        testid="audit-action"
      />
      <label class="flex flex-col gap-1 text-small text-[var(--muted)]">
        {{ t('events.from') }}
        <input
          v-model="filters.from"
          type="date"
          class="h-8 rounded-[var(--radius-control)] border border-[var(--line-strong)] bg-[var(--surface)] px-2 text-small text-[var(--ink)]"
          data-testid="audit-from"
        />
      </label>
      <label class="flex flex-col gap-1 text-small text-[var(--muted)]">
        {{ t('events.to') }}
        <input
          v-model="filters.to"
          type="date"
          class="h-8 rounded-[var(--radius-control)] border border-[var(--line-strong)] bg-[var(--surface)] px-2 text-small text-[var(--ink)]"
          data-testid="audit-to"
        />
      </label>
      <Button v-if="active" variant="ghost" size="sm" data-testid="audit-reset" @click="reset">
        {{ t('common.reset') }}
      </Button>
    </section>

    <ErrorState v-if="failed" @retry="load(page)" />
    <div v-else-if="loading && !rows.length" class="hv-surface flex flex-col gap-3 p-4">
      <Skeleton v-for="i in 6" :key="i" block height="44px" />
    </div>
    <EmptyState
      v-else-if="!rows.length"
      :title="t('audit.emptyTitle')"
      :text="active ? t('events.emptyFiltered') : t('audit.emptyText')"
      icon="shield"
    >
      <Button v-if="active" @click="reset">{{ t('common.reset') }}</Button>
    </EmptyState>

    <div v-else class="hv-surface overflow-hidden" data-testid="audit-list">
      <ul class="divide-y divide-[var(--line)]">
        <li
          v-for="l in rows"
          :key="l.id"
          :data-testid="`audit-row-${l.action}`"
          :class="isImpersonation(l) ? 'bg-brand/8' : ''"
        >
          <button
            type="button"
            class="grid w-full grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 gap-y-1 px-4 py-3 text-left hover:bg-[var(--surface-2)] md:grid-cols-[150px_170px_minmax(0,1fr)_auto]"
            :aria-expanded="open.has(l.id)"
            @click="toggle(l.id)"
          >
            <span class="tabular text-small text-[var(--ink-2)] md:text-body">{{
              dateTime(l.created_at)
            }}</span>
            <span class="truncate font-medium md:order-none">{{
              l.user?.name ?? t('audit.system')
            }}</span>
            <span class="col-span-2 flex min-w-0 flex-wrap items-center gap-2 md:col-span-1">
              <Badge :tone="isImpersonation(l) ? 'warning' : 'neutral'">{{
                actionLabel(l.action)
              }}</Badge>
              <span class="truncate text-small text-[var(--muted)]">{{ subject(l) }}</span>
            </span>
            <Icon
              name="chevronDown"
              :size="16"
              class="text-[var(--muted)] transition-transform"
              :class="open.has(l.id) ? 'rotate-180' : ''"
            />
          </button>
          <div
            v-if="open.has(l.id)"
            class="border-t border-[var(--line)] bg-[var(--surface-2)]/50 px-4 py-3"
            :data-testid="`audit-details-${l.id}`"
          >
            <dl
              v-if="changes(l).length"
              class="grid grid-cols-[minmax(0,160px)_1fr_1fr] gap-x-4 gap-y-1.5 text-small"
            >
              <dt class="font-medium text-[var(--muted)]">{{ t('audit.field') }}</dt>
              <dd class="font-medium text-[var(--muted)]">{{ t('audit.before') }}</dd>
              <dd class="font-medium text-[var(--muted)]">{{ t('audit.after') }}</dd>
              <template v-for="c in changes(l)" :key="c.key">
                <dt class="truncate font-mono">{{ c.key }}</dt>
                <dd class="font-mono break-all text-[var(--muted)]">{{ c.before }}</dd>
                <dd class="font-mono break-all">{{ c.after }}</dd>
              </template>
            </dl>
            <p v-else class="text-small text-[var(--muted)]">{{ t('audit.noDetails') }}</p>
            <p v-if="l.ip" class="mt-2 text-small text-[var(--muted)]">{{ `IP ${l.ip}` }}</p>
          </div>
        </li>
      </ul>
      <div
        class="flex items-center justify-between gap-3 border-t border-[var(--line)] px-4 py-2 text-small text-[var(--muted)]"
      >
        <span class="tabular">{{ t('common.page', { page, total: lastPage }) }}</span>
        <span class="flex gap-2">
          <Button
            size="sm"
            :disabled="page <= 1 || loading"
            data-testid="audit-prev"
            @click="load(page - 1)"
            >{{ t('common.prev') }}</Button
          >
          <Button
            size="sm"
            :disabled="page >= lastPage || loading"
            data-testid="audit-next"
            @click="load(page + 1)"
            >{{ t('common.next') }}</Button
          >
        </span>
      </div>
    </div>
  </div>
</template>
