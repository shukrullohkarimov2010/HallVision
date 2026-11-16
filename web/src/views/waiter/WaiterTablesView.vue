<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import type { Table, TableStatus, Zone } from '@/api/types'
import { zonesApi } from '@/api/venues'
import { STATUS_COLOR } from '@/lib/status'
import EmptyState from '@/components/ui/EmptyState.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import WaiterTableCard from '@/components/waiter/WaiterTableCard.vue'
import { useClock } from '@/composables/useClock'
import { useWaiterActions } from '@/composables/useWaiterActions'
import { useHallStore } from '@/stores/hall'
import { useVenueStore } from '@/stores/venue'
import { useWaiterStore } from '@/stores/waiter'

/** "Мои столы" / "Все столы" (05 §3.9). The first tab carries the actions, the second is read-only. */
const { t } = useI18n()
const router = useRouter()
const hall = useHallStore()
const waiter = useWaiterStore()
const venues = useVenueStore()
const { now } = useClock()
const { actOnTable } = useWaiterActions()

const tab = ref<'mine' | 'all'>('mine')
const zones = ref<Zone[]>([])

onMounted(async () => {
  if (!venues.current) await venues.load()
  if (venues.current) {
    try {
      zones.value = await zonesApi.list(venues.current.id)
    } catch {
      /* zone names are optional: a role without access just sees numbers */
    }
  }
})

const zoneName = (t_: Table): string | null =>
  zones.value.find((z) => z.id === t_.zone_id)?.name ?? null

const assigned = computed(() => waiter.mine)
const hasAssignments = computed(() => assigned.value !== null)
const rows = computed(() => {
  const src = tab.value === 'mine' && assigned.value ? assigned.value : hall.active
  return hall.sortedByPriority(src)
})

const PILLS: TableStatus[] = ['waiting', 'cleaning', 'seated']
const counts = computed(() => {
  const src = tab.value === 'mine' && assigned.value ? assigned.value : hall.active
  const out = {} as Record<TableStatus, number>
  for (const s of PILLS) out[s] = src.filter((x) => x.status === s).length
  return out
})

const tabs = computed(() => [
  { value: 'mine' as const, label: t('waiter.tabs.mine'), testid: 'waiter-tab-mine' },
  { value: 'all' as const, label: t('waiter.tabs.all'), testid: 'waiter-tab-all' },
])
</script>

<template>
  <div class="flex flex-col gap-4" data-testid="waiter-tables">
    <div
      class="grid grid-cols-2 gap-1 rounded-[var(--radius-control)] bg-[var(--surface-2)] p-1"
      role="tablist"
    >
      <button
        v-for="x in tabs"
        :key="x.value"
        type="button"
        role="tab"
        :aria-selected="tab === x.value"
        :data-testid="x.testid"
        class="h-11 rounded-lg text-[15px] font-medium transition-colors"
        :class="tab === x.value ? 'bg-[var(--surface)] shadow-sm' : 'text-[var(--muted)]'"
        @click="tab = x.value"
      >
        {{ x.label }}
      </button>
    </div>

    <ul class="flex flex-wrap gap-2" :aria-label="t('hall.legend')">
      <li
        v-for="s in PILLS"
        :key="s"
        class="inline-flex items-center gap-2 rounded-full bg-[var(--surface)] px-3 py-1.5 text-body ring-1 ring-[var(--line)]"
      >
        <span class="size-2.5 rounded-full" :style="{ background: STATUS_COLOR[s] }" />
        {{ t(`hall.status.${s}`) }}
        <b class="tabular">{{ counts[s] }}</b>
      </li>
    </ul>

    <p
      v-if="tab === 'mine' && !hasAssignments && hall.loaded"
      class="rounded-[var(--radius-control)] bg-[var(--surface-2)] px-3 py-2 text-small text-[var(--muted)]"
      data-testid="waiter-no-assignments"
    >
      {{ waiter.shift ? t('waiter.noAssignments') : t('waiter.noShiftHint') }}
    </p>

    <ErrorState v-if="hall.error && !hall.loaded" @retry="venues.load(true)" />
    <div v-else-if="!hall.loaded" class="flex flex-col gap-3">
      <Skeleton v-for="i in 3" :key="i" block height="120px" />
    </div>
    <EmptyState
      v-else-if="!rows.length"
      :title="t('waiter.emptyTitle')"
      :text="t('waiter.emptyText')"
      icon="floor"
    />
    <div v-else class="flex flex-col gap-3">
      <WaiterTableCard
        v-for="tb in rows"
        :key="tb.id"
        :table="tb"
        :now="now"
        :zone-name="zoneName(tb)"
        :readonly="tab === 'all'"
        @open="router.push(`/waiter/tables/${$event.id}`)"
        @act="actOnTable"
      />
    </div>
  </div>
</template>
