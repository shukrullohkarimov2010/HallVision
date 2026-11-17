<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { Table } from '@/api/types'
import Badge from '@/components/ui/Badge.vue'
import StatusBadge from './StatusBadge.vue'
import TablePlate from './TablePlate.vue'
import TimerBadge from './TimerBadge.vue'

/** List-view card of a table (05 §3.3); also the building block of the waiter's table list. */
withDefaults(
  defineProps<{
    table: Table
    now: number
    zoneName?: string | null
    selected?: boolean
    large?: boolean
  }>(),
  { zoneName: null, selected: false, large: false },
)
const emit = defineEmits<{ select: [table: Table] }>()
const { t } = useI18n()
</script>

<template>
  <button
    type="button"
    class="hv-surface group relative flex w-full items-center gap-4 overflow-hidden p-3.5 text-left transition-[border-color,transform] hover:border-[var(--ink-2)] active:scale-[0.992]"
    :class="[selected ? 'ring-2 ring-[var(--focus)]' : '', large ? 'min-h-28' : '']"
    :data-testid="`hall-table-${table.number}`"
    :data-status="table.status"
    @click="emit('select', table)"
  >
    <TablePlate :number="table.number" :status="table.status" :size="large ? 'lg' : 'md'" />
    <span class="flex min-w-0 flex-1 flex-col items-start gap-1.5">
      <span :data-testid="`hall-status-${table.number}`" :data-status="table.status">
        <StatusBadge :status="table.status" />
      </span>
      <span class="flex flex-wrap items-center gap-x-2 gap-y-1 text-small text-[var(--muted)]">
        <span>{{ t('common.seats') }}: {{ table.seats }}</span>
        <span v-if="zoneName">{{ zoneName }}</span>
        <Badge v-if="table.soon_free" tone="violet">{{ t('hall.soonFree') }}</Badge>
      </span>
    </span>
    <TimerBadge :table="table" :now="now" bar class="min-w-24 items-end text-right" />
  </button>
</template>
