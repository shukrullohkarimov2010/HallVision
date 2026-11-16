<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { Table } from '@/api/types'
import StatusBadge from '@/components/hall/StatusBadge.vue'
import TimerBadge from '@/components/hall/TimerBadge.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { STATUS_COLOR } from '@/lib/status'
import { useOutboxStore } from '@/stores/outbox'

/**
 * Table card of the waiter app (05 §3.9): the status colour on the left edge, big number, timer, and one
 * full-width action (≥ 56 px) for the state the table is in. Queued actions show the expected status and
 * "Ожидает отправки".
 */
const props = withDefaults(
  defineProps<{ table: Table; now: number; zoneName?: string | null; readonly?: boolean }>(),
  { zoneName: null, readonly: false },
)
const emit = defineEmits<{
  open: [table: Table]
  act: [table: Table, kind: 'service_started' | 'cleaned']
}>()
const { t } = useI18n()
const outbox = useOutboxStore()

const overlay = computed(() => outbox.overlayStatus(props.table.id))
const shown = computed<Table>(() =>
  overlay.value ? { ...props.table, status: overlay.value, timer: null } : props.table,
)
const waitingToSend = computed(() => outbox.hasPendingTable(props.table.id))
const action = computed<{
  kind: 'service_started' | 'cleaned'
  label: string
  icon: string
} | null>(() => {
  if (props.readonly || waitingToSend.value) return null
  if (shown.value.status === 'seated' || shown.value.status === 'waiting')
    return { kind: 'service_started', label: t('waiter.actions.serviceStarted'), icon: 'hand' }
  if (shown.value.status === 'cleaning')
    return { kind: 'cleaned', label: t('waiter.actions.cleaned'), icon: 'broom' }
  return null
})
</script>

<template>
  <article
    class="hv-surface relative overflow-hidden"
    :class="shown.status === 'waiting' ? 'ring-2 ring-status-waiting/70' : ''"
    :data-testid="`waiter-table-card-${table.number}`"
    :data-status="shown.status"
  >
    <span
      class="absolute inset-y-0 left-0 w-2"
      :style="{ background: STATUS_COLOR[shown.status] }"
      aria-hidden="true"
    />
    <button
      type="button"
      class="flex min-h-[88px] w-full items-center gap-4 py-3 pr-4 pl-6 text-left"
      @click="emit('open', table)"
    >
      <span class="flex min-w-16 flex-col">
        <span class="tabular text-[30px] leading-9 font-semibold tracking-[-0.02em]">{{
          table.number
        }}</span>
        <span class="text-small text-[var(--muted)]"
          >{{ t('common.seats', { n: table.seats })
          }}<template v-if="zoneName"> · {{ zoneName }}</template></span
        >
      </span>
      <span class="flex min-w-0 flex-1 flex-col items-start gap-1.5">
        <span :data-testid="`waiter-status-${table.number}`" :data-status="shown.status">
          <StatusBadge :status="shown.status" size="lg" />
        </span>
        <span
          v-if="waitingToSend"
          class="inline-flex items-center gap-1.5 text-small font-medium text-amber-700 dark:text-amber-300"
          :data-testid="`waiter-pending-${table.number}`"
        >
          <Icon name="clock" :size="14" />{{ t('waiter.pending') }}
        </span>
      </span>
      <TimerBadge :table="shown" :now="now" size="md" class="items-end text-right" />
    </button>
    <div v-if="action" class="px-4 pb-4 pl-6">
      <Button
        :variant="shown.status === 'waiting' ? 'danger' : 'primary'"
        size="xl"
        block
        :icon="action.icon"
        :data-testid="`waiter-action-${table.number}`"
        @click="emit('act', table, action.kind)"
      >
        {{ action.label }}
      </Button>
    </div>
  </article>
</template>
