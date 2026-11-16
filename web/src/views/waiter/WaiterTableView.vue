<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import StatusBadge from '@/components/hall/StatusBadge.vue'
import TimerBadge from '@/components/hall/TimerBadge.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Icon from '@/components/ui/Icon.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import AlertCard from '@/components/waiter/AlertCard.vue'
import { useClock } from '@/composables/useClock'
import { useVenueTime } from '@/composables/useVenueTime'
import { useWaiterActions } from '@/composables/useWaiterActions'
import { STATUS_COLOR } from '@/lib/status'
import { useHallStore } from '@/stores/hall'
import { useNotificationsStore } from '@/stores/notifications'
import { useOutboxStore } from '@/stores/outbox'
import type { Table } from '@/api/types'

/** One table with its open alerts and the next action (05 §3.9; push deep link `/waiter/tables/{id}`). */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const hall = useHallStore()
const notifications = useNotificationsStore()
const outbox = useOutboxStore()
const { now } = useClock()
const { time } = useVenueTime()
const { actOnTable, answerAlert, busy } = useWaiterActions()

const id = computed(() => Number(route.params.id))
const table = computed(() => hall.tables[id.value] ?? null)
const overlay = computed(() => (table.value ? outbox.overlayStatus(table.value.id) : null))
const shown = computed<Table | null>(() =>
  table.value && overlay.value
    ? { ...table.value, status: overlay.value, timer: null }
    : table.value,
)
const waitingToSend = computed(() => (table.value ? outbox.hasPendingTable(table.value.id) : false))
const alerts = computed(() =>
  notifications.alerts.filter(
    (a) => (a.latest.table_id ?? a.latest.data?.table_id) === id.value && !a.resolved,
  ),
)
const action = computed(() => {
  const s = shown.value?.status
  if (waitingToSend.value) return null
  if (s === 'seated' || s === 'waiting')
    return {
      kind: 'service_started' as const,
      label: t('waiter.actions.serviceStarted'),
      icon: 'hand',
    }
  if (s === 'cleaning')
    return { kind: 'cleaned' as const, label: t('waiter.actions.cleaned'), icon: 'broom' }
  return null
})
</script>

<template>
  <div class="flex flex-col gap-4" data-testid="waiter-table">
    <button
      type="button"
      class="-ml-2 flex h-11 items-center gap-1 self-start rounded-lg px-2 font-medium text-[var(--ink-2)]"
      data-testid="waiter-back"
      @click="router.push('/waiter')"
    >
      <Icon name="chevronLeft" />{{ t('common.back') }}
    </button>

    <div v-if="!hall.loaded" class="flex flex-col gap-3">
      <Skeleton block height="180px" />
    </div>
    <EmptyState
      v-else-if="!shown"
      :title="t('common.notFound')"
      :text="t('common.notFoundText')"
      icon="floor"
    />
    <template v-else>
      <section
        class="hv-surface relative overflow-hidden p-5 pl-7"
        :data-status="shown.status"
        data-testid="waiter-table-hero"
      >
        <span
          class="absolute inset-y-0 left-0 w-2.5"
          :style="{ background: STATUS_COLOR[shown.status] }"
          aria-hidden="true"
        />
        <div class="flex items-start justify-between gap-4">
          <div>
            <p class="tabular text-[44px] leading-[48px] font-semibold tracking-[-0.03em]">
              {{ shown.number }}
            </p>
            <p class="mt-1 text-[var(--muted)]">{{ t('common.seats', { n: shown.seats }) }}</p>
          </div>
          <StatusBadge :status="shown.status" size="lg" />
        </div>
        <div class="mt-5 flex items-end justify-between gap-4">
          <TimerBadge :table="shown" :now="now" size="lg" bar class="min-w-40 flex-1" />
          <dl v-if="shown.session" class="text-right text-body">
            <dt class="text-small text-[var(--muted)]">{{ t('hall.session') }}</dt>
            <dd>{{ t('hall.seatedAt', { time: time(shown.session.seated_at) }) }}</dd>
            <dd class="text-[var(--muted)]">{{ t('hall.guests', { n: shown.session.guests }) }}</dd>
          </dl>
        </div>
        <p
          v-if="waitingToSend"
          class="mt-4 inline-flex items-center gap-1.5 font-medium text-amber-700 dark:text-amber-300"
          data-testid="waiter-table-pending"
        >
          <Icon name="clock" :size="16" />{{ t('waiter.pending') }}
        </p>
      </section>

      <Button
        v-if="action"
        :variant="shown.status === 'waiting' ? 'danger' : 'primary'"
        size="xl"
        block
        :icon="action.icon"
        :loading="busy === `table:${shown.id}`"
        data-testid="waiter-table-action"
        @click="actOnTable(shown, action.kind)"
      >
        {{ action.label }}
      </Button>

      <section v-if="alerts.length" class="flex flex-col gap-3">
        <h3 class="font-semibold">{{ t('waiter.tableAlerts') }}</h3>
        <AlertCard
          v-for="a in alerts"
          :key="a.key"
          :item="a"
          :busy="busy !== null"
          @answer="answerAlert"
          @open="() => undefined"
        />
      </section>
    </template>
  </div>
</template>
