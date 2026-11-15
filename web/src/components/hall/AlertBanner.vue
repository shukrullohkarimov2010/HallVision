<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { timerView } from '@/lib/timer'
import { useHallStore } from '@/stores/hall'

/**
 * Alerts on top of the hall (05 §3.3): tables that are waiting (derived from the live state, so it also
 * works without the alerts channel) plus alerts pushed on the channel. "Accept" only hides the item locally;
 * serving the table is confirmed by the waiter.
 */
const props = withDefaults(defineProps<{ now: number; large?: boolean }>(), { large: false })
const emit = defineEmits<{ open: [tableId: number] }>()
const { t } = useI18n()
const hall = useHallStore()
const dismissed = ref<Set<string>>(new Set())

interface Item {
  key: string
  tableId: number | null
  text: string
  sub?: string
}

const items = computed<Item[]>(() => {
  const out: Item[] = []
  const covered = new Set<number>()
  for (const a of hall.alerts) {
    if (a.data?.kind === 'summary') continue
    const tid = a.table_id ?? (typeof a.data?.table_id === 'number' ? a.data.table_id : null)
    if (tid) covered.add(tid)
    out.push({ key: `n:${a.id}`, tableId: tid, text: a.title, sub: a.body })
  }
  for (const tb of hall.active) {
    if (tb.status !== 'waiting' || covered.has(tb.id)) continue
    const v = timerView(tb, props.now)
    out.push({
      key: `t:${tb.id}:${tb.status_since ?? ''}`,
      tableId: tb.id,
      text: t('hall.alert.waiting', {
        table: tb.number,
        minutes: Math.max(1, Math.floor((v?.elapsed ?? 0) / 60)),
      }),
    })
  }
  return out.filter((i) => !dismissed.value.has(i.key))
})

function accept(key: string): void {
  dismissed.value = new Set(dismissed.value).add(key)
}
</script>

<template>
  <TransitionGroup
    v-if="items.length"
    tag="div"
    class="flex flex-col gap-2"
    enter-active-class="transition duration-200"
    enter-from-class="-translate-y-2 opacity-0"
    leave-active-class="transition duration-150"
    leave-to-class="opacity-0"
    role="alert"
    data-testid="alert-banner"
  >
    <div
      v-for="item in items"
      :key="item.key"
      class="flex items-center gap-3 rounded-[var(--radius-panel)] border border-red-500/50 bg-red-500/12 px-4 py-2.5"
      :class="large ? 'py-3.5' : ''"
      data-testid="alert-item"
    >
      <span
        class="grid size-8 shrink-0 place-items-center rounded-full bg-status-waiting text-white"
        :class="large ? 'size-11' : ''"
      >
        <Icon name="bell" :size="large ? 24 : 18" />
      </span>
      <button
        type="button"
        class="min-w-0 flex-1 text-left"
        :disabled="!item.tableId"
        @click="item.tableId && emit('open', item.tableId)"
      >
        <span
          class="block truncate font-semibold"
          :class="large ? 'text-[24px] leading-8' : 'text-[15px]'"
          >{{ item.text }}</span
        >
        <span v-if="item.sub" class="block truncate text-small text-[var(--ink-2)]">{{
          item.sub
        }}</span>
      </button>
      <Button size="sm" data-testid="alert-accept" @click="accept(item.key)">
        {{ t('hall.kiosk.accept') }}
      </Button>
    </div>
  </TransitionGroup>
</template>
