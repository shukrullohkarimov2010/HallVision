<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { Table } from '@/api/types'
import StatusBadge from '@/components/hall/StatusBadge.vue'
import TablePlate from '@/components/hall/TablePlate.vue'
import TimerBadge from '@/components/hall/TimerBadge.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useOutboxStore } from '@/stores/outbox'

/**
 * Table card of the waiter app (05 §3.9): the numbered plate in the status colour, timer, and one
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
    :class="shown.status === 'waiting' ? 'border-status-waiting ring-2 ring-status-waiting/60' : ''"
    :data-testid="`waiter-table-card-${table.number}`"
    :data-status="shown.status"
  >
    <button
      type="button"
      class="flex min-h-[96px] w-full items-center gap-4 p-4 text-left"
      @click="emit('open', table)"
    >
      <TablePlate :number="table.number" :status="shown.status" size="lg" />
      <span class="flex min-w-0 flex-1 flex-col items-start gap-1.5">
        <span :data-testid="`waiter-status-${table.number}`" :data-status="shown.status">
          <StatusBadge :status="shown.status" />
        </span>
        <span class="text-small text-[var(--muted)]"
          >{{ t('common.seats', { n: table.seats })
          }}<template v-if="zoneName"> · {{ zoneName }}</template></span
        >
        <span
          v-if="waitingToSend"
          class="inline-flex items-center gap-1.5 text-small font-semibold text-amber-700 dark:text-amber-300"
          :data-testid="`waiter-pending-${table.number}`"
        >
          <Icon name="clock" :size="14" />{{ t('waiter.pending') }}
        </span>
      </span>
      <TimerBadge :table="shown" :now="now" size="md" class="shrink-0 items-end text-right" />
    </button>
    <div v-if="action" class="px-4 pb-4">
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
