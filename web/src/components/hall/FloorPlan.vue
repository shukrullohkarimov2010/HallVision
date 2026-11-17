<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import type { Table, TableStatus } from '@/api/types'
import Icon from '@/components/ui/Icon.vue'
import { STATUS_COLOR, STATUS_ICON, STATUS_INK, SOON_FREE_COLOR } from '@/lib/status'
import { formatDuration } from '@/lib/time'
import { timerView } from '@/lib/timer'
import { layoutTransform, seatDots, tablePath } from '@/lib/tableShape'

/**
 * The hall: an SVG canvas on the editor's 1000x1000 layout coordinates (05 §3.3). Every table shows
 * number, timer and a status icon (status is never colour alone); `soon_free` adds a violet dashed outline
 * with a "next" tag, `unknown` is hatched, `waiting` pulses (disabled by prefers-reduced-motion).
 */
const props = withDefaults(
  defineProps<{
    tables: Table[]
    now: number
    selectedId?: number | null
    /** text scale: 1 for the cabinet, ~1.4 for the TV */
    scale?: number
    dark?: boolean
    /** dim every table that is not in this status */
    highlight?: TableStatus | null
  }>(),
  { selectedId: null, scale: 1, dark: false, highlight: null },
)
const emit = defineEmits<{ select: [table: Table] }>()
const { t } = useI18n()

const view = computed(() => {
  if (!props.tables.length) return { x: 0, y: 0, w: 1000, h: 600 }
  const pad = 70
  let x0 = Infinity
  let y0 = Infinity
  let x1 = -Infinity
  let y1 = -Infinity
  for (const { layout: l } of props.tables) {
    // rotation-safe bounds: the circle around the box
    const r = Math.hypot(l.w, l.h) / 2
    const cx = l.x + l.w / 2
    const cy = l.y + l.h / 2
    x0 = Math.min(x0, l.rotation % 180 === 0 ? l.x : cx - r)
    y0 = Math.min(y0, l.rotation % 180 === 0 ? l.y : cy - r)
    x1 = Math.max(x1, l.rotation % 180 === 0 ? l.x + l.w : cx + r)
    y1 = Math.max(y1, l.rotation % 180 === 0 ? l.y + l.h : cy + r)
  }
  let w = x1 - x0 + pad * 2
  let h = y1 - y0 + pad * 2
  // never zoom a tiny hall into giant tables
  const minW = 520
  const minH = 340
  const cx = (x0 + x1) / 2
  const cy = (y0 + y1) / 2
  w = Math.max(w, minW)
  h = Math.max(h, minH)
  return { x: cx - w / 2, y: cy - h / 2, w, h }
})
const viewBox = computed(() => `${view.value.x} ${view.value.y} ${view.value.w} ${view.value.h}`)

function timerText(tb: Table): string {
  const v = timerView(tb, props.now)
  return v ? formatDuration(v.elapsed) : ''
}
function aria(tb: Table): string {
  const timer = timerText(tb)
  return [
    t('hall.tableTitle', { number: tb.number }),
    t(`hall.status.${tb.status}`),
    timer,
    tb.soon_free ? t('hall.soonFree') : '',
  ]
    .filter(Boolean)
    .join(', ')
}
const sx = computed(() => props.scale)
</script>

<template>
  <svg
    :viewBox="viewBox"
    class="block h-auto w-full select-none"
    role="group"
    :aria-label="t('hall.plan')"
    data-testid="floorplan"
    preserveAspectRatio="xMidYMid meet"
  >
    <defs>
      <pattern
        id="hall-hatch"
        width="12"
        height="12"
        patternUnits="userSpaceOnUse"
        patternTransform="rotate(-45)"
      >
        <rect width="12" height="12" fill="#475569" />
        <rect width="6" height="12" fill="rgba(148,163,184,0.35)" />
      </pattern>
      <pattern id="hall-dots" width="20" height="20" patternUnits="userSpaceOnUse">
        <circle cx="1" cy="1" r="1" :fill="dark ? 'rgba(148,163,184,0.16)' : 'var(--grid-dot)'" />
      </pattern>
    </defs>
    <rect
      :x="view.x"
      :y="view.y"
      :width="view.w"
      :height="view.h"
      fill="url(#hall-dots)"
      pointer-events="none"
    />

    <g
      v-for="tb in tables"
      :key="tb.id"
      :transform="layoutTransform(tb.layout)"
      class="cursor-pointer outline-none transition-opacity"
      :opacity="highlight && highlight !== tb.status ? 0.22 : 1"
      tabindex="0"
      role="button"
      :aria-label="aria(tb)"
      :aria-pressed="tb.id === selectedId"
      :data-testid="`hall-table-${tb.number}`"
      :data-status="tb.status"
      @click="emit('select', tb)"
      @keydown.enter.prevent="emit('select', tb)"
      @keydown.space.prevent="emit('select', tb)"
    >
      <g :class="tb.status === 'waiting' ? 'animate-pulse-wait' : ''">
        <circle
          v-for="(d, i) in seatDots(tb.seats, tb.layout.w, tb.layout.h)"
          :key="i"
          :cx="d.x"
          :cy="d.y"
          r="5"
          :fill="dark ? '#2f4a43' : 'var(--line-strong)'"
        />
        <path
          :d="tablePath(tb.kind, tb.layout.w, tb.layout.h)"
          :fill="STATUS_COLOR[tb.status]"
          :fill-opacity="tb.status === 'unknown' ? 0.55 : 1"
        />
        <path
          v-if="tb.status === 'unknown'"
          :d="tablePath(tb.kind, tb.layout.w, tb.layout.h)"
          fill="url(#hall-hatch)"
          fill-opacity="0.6"
        />
        <path
          v-if="tb.soon_free"
          :d="tablePath(tb.kind, tb.layout.w + 14, tb.layout.h + 14)"
          fill="none"
          :stroke="SOON_FREE_COLOR"
          stroke-width="3.5"
          stroke-dasharray="9 6"
        />
        <path
          v-if="tb.id === selectedId"
          :d="tablePath(tb.kind, tb.layout.w + 8, tb.layout.h + 8)"
          fill="none"
          :stroke="dark ? '#63dac4' : '#0D1A16'"
          stroke-width="3"
        />
      </g>

      <!-- upright content -->
      <g
        :transform="`rotate(${-tb.layout.rotation})`"
        pointer-events="none"
        :fill="STATUS_INK[tb.status]"
      >
        <text
          text-anchor="middle"
          :y="timerText(tb) ? -4 * sx : 7 * sx"
          :font-size="24 * sx"
          font-weight="800"
          letter-spacing="-0.02em"
        >
          {{ tb.number }}
        </text>
        <text
          v-if="timerText(tb)"
          class="tabular"
          text-anchor="middle"
          :y="20 * sx"
          :font-size="17 * sx"
          font-weight="700"
          :data-testid="`hall-timer-${tb.number}`"
        >
          {{ timerText(tb) }}
        </text>
        <g :data-testid="`hall-status-${tb.number}`" :data-status="tb.status">
          <title>{{ t(`hall.status.${tb.status}`) }}</title>
          <Icon
            :name="STATUS_ICON[tb.status]"
            :size="16 * sx"
            :x="-tb.layout.w / 2 + 6"
            :y="-tb.layout.h / 2 + 6"
            :style="{ color: STATUS_INK[tb.status] }"
          />
        </g>
        <text
          :x="tb.layout.w / 2 - 7"
          :y="-tb.layout.h / 2 + 7 + 11 * sx"
          text-anchor="end"
          :font-size="11 * sx"
          opacity="0.85"
        >
          {{ tb.seats }}
        </text>
      </g>

      <g v-if="tb.soon_free" :transform="`rotate(${-tb.layout.rotation})`" pointer-events="none">
        <rect
          :x="-34 * sx"
          :y="-tb.layout.h / 2 - 30 * sx"
          :width="68 * sx"
          :height="18 * sx"
          :rx="9 * sx"
          :fill="SOON_FREE_COLOR"
        />
        <text
          text-anchor="middle"
          :y="-tb.layout.h / 2 - 17 * sx"
          :font-size="11 * sx"
          font-weight="600"
          fill="#fff"
        >
          {{ t('hall.soonFree') }}
        </text>
      </g>
    </g>
  </svg>
</template>
