<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { eventsApi } from '@/api/clips'
import { toApiError } from '@/api/errors'
import type { HallEvent, TableStatus } from '@/api/types'
import { TABLE_STATUSES } from '@/api/types'
import { tablesApi } from '@/api/venues'
import ClipModal from '@/components/events/ClipModal.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Drawer from '@/components/ui/Drawer.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import Select from '@/components/ui/Select.vue'
import { usePermissions } from '@/composables/usePermissions'
import { useVenueTime } from '@/composables/useVenueTime'
import { formatDuration } from '@/lib/time'
import { useHallStore } from '@/stores/hall'
import { useOrgStore } from '@/stores/org'
import { useUiStore } from '@/stores/ui'
import StatusBadge from './StatusBadge.vue'
import TimerBadge from './TimerBadge.vue'

/**
 * Table details (05 §3.3): current session, manual actions by role, "AI was wrong" feedback,
 * the last 10 events of the table with their clips.
 */
const props = defineProps<{ tableId: number | null; venueId: number; now: number }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const hall = useHallStore()
const org = useOrgStore()
const ui = useUiStore()
const { can } = usePermissions()
const { time } = useVenueTime()

const table = computed(() => (props.tableId ? hall.tables[props.tableId] : undefined))
const canChange = computed(() => can('table.change_status', props.venueId))
const clipsAvailable = computed(() => can('clips.view', props.venueId) && org.feature('clips'))

const reason = ref('')
const busy = ref<TableStatus | null>(null)
const feedbackOpen = ref(false)
const expected = ref<TableStatus>('free')
const events = ref<HallEvent[]>([])
const eventsLoading = ref(false)
const clipEvent = ref<HallEvent | null>(null)

const actions: { status: TableStatus; icon: string; testid: string }[] = [
  { status: 'free', icon: 'check', testid: 'hall-action-free' },
  { status: 'serving', icon: 'utensils', testid: 'hall-action-serving' },
  { status: 'cleaning', icon: 'broom', testid: 'hall-action-cleaning' },
  { status: 'reserved', icon: 'lock', testid: 'hall-action-reserved' },
]
const statusOptions = computed(() =>
  TABLE_STATUSES.map((s) => ({ value: s, label: t(`hall.status.${s}`) })),
)

const session = computed(() => table.value?.session ?? null)
const waitSeconds = computed(() => {
  const s = session.value
  if (!s?.seated_at) return null
  const end = s.first_service_at ? Date.parse(s.first_service_at) : props.now
  return Math.max(0, Math.floor((end - Date.parse(s.seated_at)) / 1000))
})
const stayView = computed(() => {
  const s = session.value
  return s?.seated_at ? Math.max(0, Math.floor((props.now - Date.parse(s.seated_at)) / 1000)) : null
})

async function loadEvents(): Promise<void> {
  if (!props.tableId) return
  eventsLoading.value = true
  try {
    events.value = (
      await eventsApi.list(props.venueId, { table_id: props.tableId, per_page: 10 })
    ).data
  } catch {
    events.value = []
  } finally {
    eventsLoading.value = false
  }
}

watch(
  () => props.tableId,
  () => {
    reason.value = ''
    feedbackOpen.value = false
    events.value = []
    void loadEvents()
  },
  { immediate: true },
)
// a status change adds an event: refresh the list
watch(
  () => table.value?.status_since,
  () => props.tableId && void loadEvents(),
)
watch(
  () => table.value?.status,
  (s) => {
    if (s) expected.value = s === 'free' ? 'seated' : 'free'
  },
  { immediate: true },
)

async function setStatus(status: TableStatus): Promise<void> {
  if (!table.value) return
  busy.value = status
  try {
    const updated = await tablesApi.setStatus(table.value.id, status, reason.value.trim())
    hall.applyTableUpdated({ table: updated, event: null })
    reason.value = ''
    ui.toast(t('hall.actions.done'), 'success')
  } catch (e) {
    const err = toApiError(e)
    if (err.status !== 403) ui.toast(err.message || t('errors.server_error'), 'error')
  } finally {
    busy.value = null
  }
}

async function sendFeedback(): Promise<void> {
  if (!table.value) return
  try {
    await tablesApi.feedback(table.value.id, {
      kind: 'wrong_status',
      expected_status: expected.value,
    })
    feedbackOpen.value = false
    ui.toast(t('hall.actions.feedbackSent'), 'success')
  } catch (e) {
    ui.toast(toApiError(e).message || t('errors.server_error'), 'error')
  }
}
</script>

<template>
  <Drawer :open="table !== undefined" testid="hall-drawer" @close="emit('close')">
    <template #title>
      <div v-if="table" class="flex items-center gap-3">
        <h2 class="tabular text-title font-semibold">
          {{ t('hall.tableTitle', { number: table.number }) }}
        </h2>
        <StatusBadge :status="table.status" />
      </div>
    </template>

    <div v-if="table" class="flex flex-col gap-6">
      <section class="flex items-end justify-between gap-4">
        <div class="flex flex-col gap-1">
          <p class="text-small text-[var(--muted)]">
            {{ t('common.seats') }}: {{ table.seats }}
            <Badge v-if="table.soon_free" tone="violet" class="ml-1">{{
              t('hall.soonFree')
            }}</Badge>
          </p>
          <TimerBadge :table="table" :now="now" size="lg" bar />
        </div>
      </section>

      <section :aria-label="t('hall.session')">
        <h3 class="mb-2 font-semibold">{{ t('hall.session') }}</h3>
        <dl
          v-if="session"
          class="grid grid-cols-2 gap-x-4 gap-y-3 text-body"
          data-testid="hall-session"
        >
          <div>
            <dt class="text-small text-[var(--muted)]">{{ t('hall.sessionSeated') }}</dt>
            <dd class="tabular">{{ time(session.seated_at) }}</dd>
          </div>
          <div>
            <dt class="text-small text-[var(--muted)]">{{ t('hall.sessionGuests') }}</dt>
            <dd class="tabular">{{ session.guests }}</dd>
          </div>
          <div>
            <dt class="text-small text-[var(--muted)]">{{ t('hall.waitTime') }}</dt>
            <dd class="tabular">{{ waitSeconds !== null ? formatDuration(waitSeconds) : '—' }}</dd>
          </div>
          <div>
            <dt class="text-small text-[var(--muted)]">{{ t('hall.stayTime') }}</dt>
            <dd class="tabular">{{ stayView !== null ? formatDuration(stayView) : '—' }}</dd>
          </div>
        </dl>
        <p v-else class="text-body text-[var(--muted)]">{{ t('hall.noSession') }}</p>
      </section>

      <section v-if="canChange" :aria-label="t('hall.actions.title')" class="flex flex-col gap-3">
        <h3 class="font-semibold">{{ t('hall.actions.title') }}</h3>
        <Input
          v-model="reason"
          :label="t('hall.actions.reason')"
          :placeholder="t('hall.actions.reasonPlaceholder')"
          testid="hall-reason"
        />
        <div class="grid grid-cols-2 gap-2">
          <Button
            v-for="a in actions"
            :key="a.status"
            :icon="a.icon"
            :loading="busy === a.status"
            :disabled="table.status === a.status || busy !== null"
            :data-testid="a.testid"
            @click="setStatus(a.status)"
          >
            {{ t(`hall.actions.${a.status}`) }}
          </Button>
        </div>
      </section>

      <section class="flex flex-col gap-2">
        <Button
          v-if="!feedbackOpen"
          variant="ghost"
          icon="thumbDown"
          class="self-start"
          data-testid="hall-feedback"
          @click="feedbackOpen = true"
        >
          {{ t('hall.actions.feedback') }}
        </Button>
        <div v-else class="flex flex-wrap items-end gap-2" data-testid="hall-feedback-form">
          <Select
            v-model="expected"
            :label="t('hall.actions.expected')"
            :options="statusOptions"
            size="sm"
            class="min-w-44 flex-1"
            testid="hall-feedback-status"
          />
          <Button
            variant="primary"
            size="sm"
            data-testid="hall-feedback-send"
            @click="sendFeedback"
          >
            {{ t('common.send') }}
          </Button>
          <Button variant="ghost" size="sm" @click="feedbackOpen = false">{{
            t('common.cancel')
          }}</Button>
        </div>
      </section>

      <section :aria-label="t('hall.lastEvents')">
        <h3 class="mb-2 font-semibold">{{ t('hall.lastEvents') }}</h3>
        <p v-if="!events.length && !eventsLoading" class="text-body text-[var(--muted)]">
          {{ t('hall.noEvents') }}
        </p>
        <ul class="flex flex-col" data-testid="hall-events">
          <li
            v-for="e in events"
            :key="e.id"
            class="flex items-center gap-3 border-b border-[var(--line)] py-2 last:border-0"
          >
            <span class="tabular w-12 shrink-0 text-small text-[var(--muted)]">{{
              time(e.occurred_at)
            }}</span>
            <span class="min-w-0 flex-1 truncate text-body">{{ t(`events.type.${e.type}`) }}</span>
            <button
              v-if="e.clip && clipsAvailable"
              type="button"
              class="inline-flex items-center gap-1 rounded-md px-2 py-1 text-small text-brand hover:bg-[var(--surface-2)]"
              data-testid="hall-open-clip"
              @click="clipEvent = e"
            >
              <Icon name="video" :size="14" />
              {{ t('hall.openClip') }}
            </button>
          </li>
        </ul>
      </section>
    </div>

    <ClipModal
      :event="clipEvent"
      :can-delete="can('clips.view', venueId)"
      @close="clipEvent = null"
      @deleted="loadEvents"
    />
  </Drawer>
</template>
