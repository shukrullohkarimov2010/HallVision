<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { Table } from '@/api/types'
import Badge from '@/components/ui/Badge.vue'
import { STATUS_COLOR } from '@/lib/status'
import StatusBadge from './StatusBadge.vue'
import TimerBadge from './TimerBadge.vue'

/** List-view card of a table (05 §3.3); also the building block of the waiter's table list. */
const props = withDefaults(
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
const edge = computed(() => STATUS_COLOR[props.table.status])
</script>

<template>
  <button
    type="button"
    class="hv-surface group relative flex w-full items-center gap-4 overflow-hidden py-3 pr-4 pl-5 text-left transition-shadow hover:shadow-lg"
    :class="[selected ? 'ring-2 ring-[var(--focus)]' : '', large ? 'min-h-24' : '']"
    :data-testid="`hall-table-${table.number}`"
    :data-status="table.status"
    @click="emit('select', table)"
  >
    <span
      class="absolute inset-y-0 left-0 w-1.5"
      :style="{ background: edge }"
      aria-hidden="true"
    />
    <span class="flex min-w-14 flex-col">
      <span class="tabular text-[22px] leading-7 font-semibold">{{ table.number }}</span>
      <span class="text-small text-[var(--muted)]">{{ t('common.seats') }}: {{ table.seats }}</span>
    </span>
    <span class="flex min-w-0 flex-1 flex-col items-start gap-1.5">
      <span :data-testid="`hall-status-${table.number}`" :data-status="table.status">
        <StatusBadge :status="table.status" />
      </span>
      <span class="flex flex-wrap items-center gap-2 text-small text-[var(--muted)]">
        <span v-if="zoneName">{{ zoneName }}</span>
        <Badge v-if="table.soon_free" tone="violet">{{ t('hall.soonFree') }}</Badge>
      </span>
    </span>
    <TimerBadge :table="table" :now="now" bar class="min-w-24 items-end text-right" />
  </button>
</template>
