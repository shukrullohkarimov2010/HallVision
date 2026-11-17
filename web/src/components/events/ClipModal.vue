<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '@/api/errors'
import { clipsApi } from '@/api/clips'
import type { HallEvent, TableStatus } from '@/api/types'
import { tablesApi } from '@/api/venues'
import StatusBadge from '@/components/hall/StatusBadge.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import Modal from '@/components/ui/Modal.vue'
import Select from '@/components/ui/Select.vue'
import { useVenueTime } from '@/composables/useVenueTime'
import { TABLE_STATUSES } from '@/api/types'
import { useUiStore } from '@/stores/ui'

/**
 * Clip of an event: the video comes from a pre-signed URL; opening it is logged by the server
 * (`clip_access_logs`), so the user is told (05 §3.5). Owners and managers can delete the clip
 * or flag the event as a false detection.
 */
const props = defineProps<{ event: HallEvent | null; canDelete: boolean }>()
const emit = defineEmits<{ close: []; deleted: [clipId: number] }>()
const { t } = useI18n()
const ui = useUiStore()
const { dateTime } = useVenueTime()

const url = ref<string | null>(null)
const state = ref<'loading' | 'ready' | 'error' | 'disabled' | 'pending' | 'none'>('loading')
const confirmDelete = ref(false)
const deleting = ref(false)
const expected = ref<TableStatus>('free')
const flagged = ref(false)

const clipId = computed(() => props.event?.clip?.id ?? null)
const statusOptions = computed(() =>
  TABLE_STATUSES.map((s) => ({ value: s, label: t(`hall.status.${s}`) })),
)

async function load(): Promise<void> {
  url.value = null
  flagged.value = false
  if (!clipId.value) {
    state.value = 'none'
    return
  }
  if (props.event?.clip?.status !== 'ready') {
    state.value = 'pending'
    return
  }
  state.value = 'loading'
  try {
    url.value = (await clipsApi.show(clipId.value)).url
    state.value = 'ready'
  } catch (e) {
    const err = toApiError(e)
    state.value = err.status === 403 ? 'disabled' : err.status === 409 ? 'pending' : 'error'
  }
}
watch(
  () => props.event?.id,
  () => {
    expected.value = (props.event?.from_status as TableStatus | null) ?? 'free'
    void load()
  },
  { immediate: true },
)

async function remove(): Promise<void> {
  if (!clipId.value) return
  deleting.value = true
  try {
    await clipsApi.remove(clipId.value)
    ui.toast(t('common.deleted'), 'success')
    emit('deleted', clipId.value)
    confirmDelete.value = false
    emit('close')
  } catch (e) {
    ui.toast(toApiError(e).message || t('errors.server_error'), 'error')
  } finally {
    deleting.value = false
  }
}

async function flag(): Promise<void> {
  const tableId = props.event?.table_id
  if (!tableId) return
  try {
    await tablesApi.feedback(tableId, { kind: 'wrong_status', expected_status: expected.value })
    flagged.value = true
    ui.toast(t('events.falsePositiveSent'), 'success')
  } catch (e) {
    ui.toast(toApiError(e).message || t('errors.server_error'), 'error')
  }
}
</script>

<template>
  <Modal
    :open="event !== null"
    :title="event ? t(`events.type.${event.type}`) : undefined"
    size="lg"
    testid="clip-modal"
    @close="emit('close')"
  >
    <template v-if="event">
      <p class="mb-3 flex flex-wrap items-center gap-2 text-body text-[var(--muted)]">
        <span class="tabular">{{ dateTime(event.occurred_at) }}</span>
        <Badge v-if="event.table_number" tone="neutral">{{ event.table_number }}</Badge>
        <StatusBadge v-if="event.to_status" :status="event.to_status" size="sm" />
      </p>

      <div class="relative aspect-video overflow-hidden rounded-[var(--radius-panel)] bg-[#0a1411]">
        <video
          v-if="url"
          :src="url"
          controls
          autoplay
          muted
          playsinline
          class="size-full"
          data-testid="clip-video"
        />
        <div
          v-else
          class="absolute inset-0 grid place-items-center p-6 text-center text-body text-[#b6c8c0]"
          role="status"
        >
          <span v-if="state === 'loading'" class="flex items-center gap-2">
            <span
              class="size-4 animate-spin rounded-full border-2 border-current border-r-transparent"
            />
            {{ t('common.loading') }}
          </span>
          <span v-else-if="state === 'none'">{{ t('events.clipNone') }}</span>
          <span v-else-if="state === 'pending'">{{ t('events.clipPending') }}</span>
          <span v-else-if="state === 'disabled'">{{ t('events.clipDisabled') }}</span>
          <span v-else>{{ t('events.clipError') }}</span>
        </div>
      </div>

      <p
        class="mt-3 flex items-start gap-2 text-small text-[var(--muted)]"
        data-testid="clip-log-notice"
      >
        <span class="mt-1 size-1.5 shrink-0 rounded-full bg-brand" aria-hidden="true" />
        {{ t('events.viewLogged') }}
      </p>

      <div class="mt-4 flex flex-wrap items-end gap-3 border-t border-[var(--line)] pt-4">
        <template v-if="event.table_id">
          <Select
            v-model="expected"
            :label="t('events.expectedStatus')"
            :options="statusOptions"
            size="sm"
            class="w-44"
            testid="clip-expected"
          />
          <Button
            icon="thumbDown"
            :disabled="flagged"
            data-testid="clip-false-positive"
            @click="flag"
          >
            {{ flagged ? t('events.falsePositiveSent') : t('events.falsePositive') }}
          </Button>
        </template>
        <Button
          v-if="canDelete"
          class="ml-auto"
          variant="danger"
          icon="trash"
          data-testid="clip-delete"
          @click="confirmDelete = true"
        >
          {{ t('events.deleteClip') }}
        </Button>
      </div>
    </template>
  </Modal>

  <ConfirmDialog
    :open="confirmDelete"
    :title="t('events.deleteClipTitle')"
    :text="t('events.deleteClipText')"
    :confirm-label="t('events.deleteClip')"
    :loading="deleting"
    danger
    @cancel="confirmDelete = false"
    @confirm="remove"
  />
</template>
