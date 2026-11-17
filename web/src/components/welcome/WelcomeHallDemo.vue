<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { TableStatus } from '@/api/types'
import Icon from '@/components/ui/Icon.vue'
import TablePlate from '@/components/hall/TablePlate.vue'

/**
 * The one moving thing on the welcome page: a small hall that plays a short story on a loop (guests sit down,
 * wait, a waiter takes the call, the table is cleaned). It uses the real table plates of the product, so what
 * people see here is what they get. With reduced motion it stays on the frame that tells the story best.
 */
const { t } = useI18n()

const numbers = ['T01', 'T02', 'T03', 'T04', 'T05', 'T06', 'T07', 'T08']
type Row = [
  TableStatus,
  TableStatus,
  TableStatus,
  TableStatus,
  TableStatus,
  TableStatus,
  TableStatus,
  TableStatus,
]
const BASE: Row = ['free', 'serving', 'seated', 'free', 'cleaning', 'serving', 'free', 'reserved']
const frames: { rows: Row; caption: string | null; alert: boolean; accepted: boolean }[] = [
  { rows: BASE, caption: null, alert: false, accepted: false },
  {
    rows: ['seated', ...BASE.slice(1)] as Row,
    caption: 'welcome.demoSit',
    alert: false,
    accepted: false,
  },
  {
    rows: ['waiting', ...BASE.slice(1)] as Row,
    caption: 'welcome.demoWait',
    alert: true,
    accepted: false,
  },
  {
    rows: ['serving', ...BASE.slice(1)] as Row,
    caption: 'welcome.demoServe',
    alert: true,
    accepted: true,
  },
  {
    rows: ['serving', 'serving', 'seated', 'free', 'free', 'serving', 'free', 'reserved'],
    caption: 'welcome.demoClean',
    alert: false,
    accepted: false,
  },
]

const index = ref(0)
const frame = computed(() => frames[index.value])
let timer: ReturnType<typeof setInterval> | undefined

onMounted(() => {
  const still =
    typeof window.matchMedia === 'function' &&
    window.matchMedia('(prefers-reduced-motion: reduce)').matches
  if (still) {
    index.value = 2
    return
  }
  timer = setInterval(() => (index.value = (index.value + 1) % frames.length), 2400)
})
onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <div
    class="hv-grid hv-surface relative overflow-hidden p-4 sm:p-6"
    role="img"
    :aria-label="t('welcome.demoLabel')"
    data-testid="welcome-demo"
  >
    <ul
      class="grid grid-cols-4 justify-items-center gap-x-2 gap-y-4 sm:gap-x-4 sm:gap-y-6"
      aria-hidden="true"
    >
      <li v-for="(n, i) in numbers" :key="n" class="flex flex-col items-center gap-1.5">
        <TablePlate
          :number="n"
          :status="frame.rows[i]"
          size="md"
          class="transition-colors duration-500 sm:size-[76px] sm:text-[34px]"
        />
        <span
          class="hidden text-center text-small leading-4 font-semibold text-[var(--ink-2)] sm:block"
        >
          {{ t(`hall.status.${frame.rows[i]}`) }}
        </span>
      </li>
    </ul>

    <div class="mt-6 h-[76px] sm:h-[84px]" aria-hidden="true">
      <Transition
        enter-active-class="transition duration-300"
        enter-from-class="translate-y-3 opacity-0"
        leave-active-class="transition duration-200"
        leave-to-class="opacity-0"
        mode="out-in"
      >
        <div
          v-if="frame.alert"
          :key="frame.accepted ? 'accepted' : 'alert'"
          class="hv-pop flex items-center gap-3 rounded-[18px] border border-red-500/40 bg-[var(--surface)] p-3 pr-3.5"
        >
          <span
            class="grid size-10 shrink-0 place-items-center rounded-full bg-status-waiting text-white"
          >
            <Icon name="bell" :size="20" />
          </span>
          <span class="min-w-0 flex-1 text-body leading-5 font-bold">
            {{ t('welcome.demoAlert', { number: 'T01', min: 5 }) }}
          </span>
          <span
            class="inline-flex h-10 shrink-0 items-center gap-1.5 rounded-[var(--radius-control)] px-4 font-semibold transition-colors duration-300"
            :class="frame.accepted ? 'bg-status-free text-[#052e16]' : 'bg-brand text-on-brand'"
          >
            <Icon v-if="frame.accepted" name="check" :size="18" />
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
