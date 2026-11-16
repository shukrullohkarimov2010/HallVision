<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Icon from '@/components/ui/Icon.vue'
import { useClock } from '@/composables/useClock'
import { intlLocale } from '@/lib/time'
import type { AckAction } from '@/api/types'
import type { AlertItem } from '@/stores/notifications'
import { useOutboxStore } from '@/stores/outbox'

/**
 * Alert of the waiter (05 §3.9): "Принял" / "Иду" / "Ложно" as big buttons; swipe left = false alarm.
 * An answered alert shows what was answered and, offline, "Ожидает отправки".
 */
const props = defineProps<{ item: AlertItem; busy?: boolean }>()
const emit = defineEmits<{
  answer: [item: AlertItem, action: AckAction]
  open: [tableId: number]
}>()
const { t, locale } = useI18n()
const outbox = useOutboxStore()
const { now } = useClock()

const n = computed(() => props.item.latest)
const tableNo = computed(() => String(n.value.data?.table_number ?? ''))
const tableId = computed(
  () => n.value.table_id ?? (n.value.data?.table_id as number | undefined) ?? null,
)
const state = computed<'open' | 'answered' | 'resolved'>(() =>
  props.item.answered ? 'answered' : props.item.resolved ? 'resolved' : 'open',
)
const queued = computed(() => outbox.hasPendingAck(n.value.id))
const answeredAction = computed(() => props.item.answered?.ack_action ?? null)

const ago = computed(() => {
  const sent = Date.parse(props.item.latest.sent_at ?? '')
  if (!Number.isFinite(sent)) return ''
  const sec = Math.max(0, Math.round((now.value - sent) / 1000))
  const rtf = new Intl.RelativeTimeFormat(intlLocale(locale.value), { numeric: 'auto' })
  return sec < 60 ? rtf.format(0, 'second') : rtf.format(-Math.round(sec / 60), 'minute')
})

/* swipe left → false alarm */
const dx = ref(0)
let startX: number | null = null
const THRESHOLD = 96
function down(e: PointerEvent): void {
  if (state.value !== 'open') return
  startX = e.clientX
}
function move(e: PointerEvent): void {
  if (startX === null) return
  dx.value = Math.min(0, e.clientX - startX)
}
function up(): void {
  if (startX === null) return
  const done = dx.value <= -THRESHOLD
  startX = null
  dx.value = 0
  if (done) emit('answer', props.item, 'false_alarm')
}
</script>

<template>
  <div
    class="relative overflow-hidden rounded-[var(--radius-panel)]"
    :data-testid="`waiter-alert-${tableNo}`"
    :data-state="state"
  >
    <!-- revealed under the card while swiping -->
    <div
      class="absolute inset-0 flex items-center justify-end gap-2 bg-slate-600 pr-6 font-medium text-white"
      :style="{ opacity: dx < 0 ? 1 : 0 }"
      aria-hidden="true"
    >
      <Icon name="thumbDown" />{{ t('waiter.ackShort.false_alarm') }}
    </div>
    <article
      class="hv-surface relative touch-pan-y p-4 transition-transform"
      :class="[
        startX === null ? 'duration-200' : 'duration-0',
        state === 'open' ? 'border-l-4 border-l-status-waiting' : 'bg-[var(--surface-2)]',
      ]"
      :style="{ transform: `translateX(${dx}px)` }"
      @pointerdown="down"
      @pointermove="move"
      @pointerup="up"
      @pointercancel="up"
    >
      <header class="flex items-start gap-3">
        <span
          v-if="tableNo"
          class="tabular grid min-h-12 min-w-12 place-items-center rounded-xl bg-status-waiting px-2 text-[18px] font-semibold text-white"
          :class="state !== 'open' ? '!bg-[var(--surface-2)] !text-[var(--ink-2)]' : ''"
          >{{ tableNo }}</span
        >
        <div class="min-w-0 flex-1">
          <p class="text-[16px] leading-6 font-semibold">{{ n.title }}</p>
          <p class="text-body text-[var(--ink-2)]">{{ n.body }}</p>
        </div>
        <span class="tabular shrink-0 text-small text-[var(--muted)]">{{ ago }}</span>
      </header>

      <div v-if="state === 'open'" class="mt-4 flex flex-col gap-2">
        <button
          type="button"
          class="h-14 rounded-[var(--radius-control)] bg-amber text-[16px] font-semibold text-slate-950 active:translate-y-px disabled:opacity-60"
          :disabled="busy"
          data-testid="waiter-btn-accept"
          @click="emit('answer', item, 'accepted')"
        >
          {{ t('waiter.ackShort.accepted') }}
        </button>
        <div class="grid grid-cols-2 gap-2">
          <button
            type="button"
            class="h-12 rounded-[var(--radius-control)] border border-[var(--line-strong)] bg-[var(--surface)] font-medium active:translate-y-px disabled:opacity-60"
            :disabled="busy"
            data-testid="waiter-btn-on-my-way"
            @click="emit('answer', item, 'on_my_way')"
          >
            {{ t('waiter.ackShort.on_my_way') }}
          </button>
          <button
            type="button"
            class="h-12 rounded-[var(--radius-control)] border border-[var(--line-strong)] bg-[var(--surface)] font-medium text-[var(--ink-2)] active:translate-y-px disabled:opacity-60"
            :disabled="busy"
            data-testid="waiter-btn-false"
            @click="emit('answer', item, 'false_alarm')"
          >
            {{ t('waiter.ackShort.false_alarm') }}
          </button>
        </div>
        <p class="text-center text-small text-[var(--muted)]">{{ t('waiter.swipeHint') }}</p>
      </div>

      <footer v-else class="mt-3 flex flex-wrap items-center gap-3 text-small">
        <span
          v-if="state === 'answered'"
          class="inline-flex items-center gap-1.5 font-medium text-status-free"
          data-testid="waiter-alert-answered"
        >
          <Icon name="check" :size="15" />{{ t(`waiter.ack.${answeredAction ?? 'accepted'}`) }}
        </span>
        <span v-else class="inline-flex items-center gap-1.5 text-[var(--muted)]">
          <Icon name="check" :size="15" />{{ t('waiter.resolved') }}
        </span>
        <span
          v-if="queued"
          class="inline-flex items-center gap-1.5 font-medium text-amber-700 dark:text-amber-300"
          data-testid="waiter-alert-pending"
        >
          <Icon name="clock" :size="14" />{{ t('waiter.pending') }}
        </span>
        <button
          v-if="tableId"
          type="button"
          class="ml-auto font-medium text-azure underline-offset-4 hover:underline"
          @click="emit('open', tableId)"
        >
          {{ t('waiter.openTable') }}
        </button>
      </footer>
    </article>
  </div>
</template>
