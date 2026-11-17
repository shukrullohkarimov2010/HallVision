<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { Table } from '@/api/types'
import { formatDuration } from '@/lib/time'
import { timerView } from '@/lib/timer'

/**
 * mm:ss timer of a table (05 §3.3). A seated table counts towards the wait threshold ("ждёт 02:41"),
 * a waiting one is the same timer past the threshold (red, pulsing); serving and cleaning count up.
 */
const props = withDefaults(
  defineProps<{ table: Table; now: number; size?: 'sm' | 'md' | 'lg'; bar?: boolean }>(),
  { size: 'md', bar: false },
)
const { t } = useI18n()
const view = computed(() => timerView(props.table, props.now))
const text = computed(() => (view.value ? formatDuration(view.value.elapsed) : ''))
const label = computed(() => {
  const v = view.value
  if (!v) return ''
  if (v.type === 'wait') return t('hall.waitsFor', { time: text.value })
  return text.value
})
const hint = computed(() => {
  const v = view.value
  if (!v || v.type !== 'wait' || !v.threshold) return ''
  return v.over ? '' : t('hall.toThreshold', { time: formatDuration(v.remaining) })
})
</script>

<template>
  <span
    v-if="view"
    class="tabular inline-flex flex-col"
    :class="[
      size === 'lg'
        ? 'text-[38px] leading-[44px]'
        : size === 'sm'
          ? 'text-small'
          : 'text-[20px] leading-6',
      'font-extrabold tracking-[-0.02em]',
      table.status === 'waiting' ? 'animate-pulse-wait text-red-600 dark:text-red-400' : '',
    ]"
    :data-testid="`hall-timer-${table.number}`"
  >
    <span>{{ label }}</span>
    <span v-if="hint" class="text-small font-normal text-[var(--muted)]">{{ hint }}</span>
    <span
      v-if="bar && view.threshold"
      class="mt-1 block h-1 w-full overflow-hidden rounded-full bg-[var(--line)]"
      aria-hidden="true"
    >
      <span
        class="block h-full rounded-full"
        :class="view.over ? 'bg-status-waiting' : 'bg-status-seated'"
        :style="{ width: `${Math.min(100, view.ratio * 100)}%` }"
      />
    </span>
  </span>
</template>
