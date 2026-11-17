<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { Table, TableKind, TableStatus } from '@/api/types'
import FloorPlan from '@/components/hall/FloorPlan.vue'
import Icon from '@/components/ui/Icon.vue'

/**
 * The one moving thing on the welcome page: the product's own hall plan playing a short story on a loop
 * (guests sit down, wait, a waiter takes the call, a table is cleaned). It is the real FloorPlan component,
 * so visitors see what they will get. With reduced motion it stays on the frame that tells the story best.
 */
const { t } = useI18n()
const venueName = 'Demo Cafe'

interface Spot {
  number: string
  kind: TableKind
  seats: number
  x: number
  y: number
  w: number
  h: number
}
const spots: Spot[] = [
  { number: 'T01', kind: 'table', seats: 4, x: 40, y: 40, w: 130, h: 96 },
  { number: 'T02', kind: 'table', seats: 4, x: 230, y: 40, w: 130, h: 96 },
  { number: 'T03', kind: 'table', seats: 6, x: 420, y: 40, w: 170, h: 96 },
  { number: 'T04', kind: 'table', seats: 2, x: 40, y: 200, w: 96, h: 96 },
  { number: 'T05', kind: 'table', seats: 4, x: 230, y: 200, w: 130, h: 96 },
  { number: 'T06', kind: 'table', seats: 4, x: 420, y: 200, w: 130, h: 96 },
  { number: 'B1', kind: 'bar', seats: 5, x: 40, y: 360, w: 340, h: 54 },
]
const BASE: TableStatus[] = ['free', 'serving', 'seated', 'free', 'cleaning', 'serving', 'reserved']
function row(first: TableStatus, over: Record<number, TableStatus> = {}): TableStatus[] {
  const r = [...BASE]
  r[0] = first
  for (const [i, s] of Object.entries(over)) r[Number(i)] = s
  return r
}
const frames: { rows: TableStatus[]; caption: string | null; alert: boolean; accepted: boolean }[] =
  [
    { rows: BASE, caption: null, alert: false, accepted: false },
    { rows: row('seated'), caption: 'welcome.demoSit', alert: false, accepted: false },
    { rows: row('waiting'), caption: 'welcome.demoWait', alert: true, accepted: false },
    { rows: row('serving'), caption: 'welcome.demoServe', alert: true, accepted: true },
    {
      rows: row('serving', { 4: 'free' }),
      caption: 'welcome.demoClean',
      alert: false,
      accepted: false,
    },
  ]

const index = ref(0)
const frame = computed(() => frames[index.value])
const tables = computed<Table[]>(() =>
  spots.map(
    (s, i) =>
      ({
        id: i + 1,
        venue_id: 1,
        zone_id: null,
        number: s.number,
        seats: s.seats,
        kind: s.kind,
        status: frame.value.rows[i],
        status_since: null,
        timer: null,
        session: null,
        soon_free: false,
        predicted_free_at: null,
        layout: { x: s.x, y: s.y, w: s.w, h: s.h, rotation: 0 },
        is_active: true,
      }) as Table,
  ),
)
const now = ref(Date.now())
let timer: ReturnType<typeof setInterval> | undefined

onMounted(() => {
  const still =
    typeof window.matchMedia === 'function' &&
    window.matchMedia('(prefers-reduced-motion: reduce)').matches
  if (still) {
    index.value = 2
    return
  }
  timer = setInterval(() => {
    index.value = (index.value + 1) % frames.length
    now.value = Date.now()
  }, 2600)
})
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <div class="hv-surface hv-pop relative overflow-hidden" data-testid="welcome-demo">
    <div
      class="flex items-center gap-2 border-b border-[var(--line)] px-4 py-2.5 text-small font-semibold text-[var(--muted)]"
    >
      <span class="size-2 rounded-full bg-status-free" aria-hidden="true" />
      {{ venueName }}
    </div>
    <div role="img" :aria-label="t('welcome.demoLabel')" class="px-2 pt-2">
      <FloorPlan :tables="tables" :now="now" :scale="1.15" class="pointer-events-none" />
    </div>

    <div class="relative h-[84px] px-4 pb-4" aria-hidden="true">
      <Transition
        enter-active-class="transition duration-300"
        enter-from-class="translate-y-2 opacity-0"
        leave-active-class="transition duration-150"
        leave-to-class="opacity-0"
        mode="out-in"
      >
        <div
          v-if="frame.alert"
          :key="frame.accepted ? 'accepted' : 'alert'"
          class="flex h-full items-center gap-3 rounded-[16px] border border-[var(--line-strong)] bg-[var(--surface-2)] px-3"
        >
          <span
            class="grid size-9 shrink-0 place-items-center rounded-full bg-status-waiting text-white"
          >
            <Icon name="bell" :size="18" />
          </span>
          <span class="min-w-0 flex-1 text-body leading-5 font-semibold">
            {{ t('welcome.demoAlert', { number: 'T01', min: 5 }) }}
          </span>
          <span
            class="inline-flex h-9 shrink-0 items-center gap-1.5 rounded-[10px] px-3.5 text-small font-semibold transition-colors duration-300"
            :class="frame.accepted ? 'bg-status-free text-[#052e16]' : 'bg-brand text-on-brand'"
          >
            <Icon v-if="frame.accepted" name="check" :size="16" />
            {{ t('welcome.demoAccept') }}
          </span>
        </div>
        <p
          v-else-if="frame.caption"
          :key="frame.caption"
          class="flex h-full items-center justify-center text-center text-body font-semibold text-[var(--ink-2)]"
        >
          {{ t(frame.caption, { number: 'T01' }) }}
        </p>
      </Transition>
    </div>
  </div>
</template>
