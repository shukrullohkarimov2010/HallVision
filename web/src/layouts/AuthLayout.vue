<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { RouterView } from 'vue-router'
import BrandMark from '@/components/BrandMark.vue'
import LocaleSwitch from '@/components/LocaleSwitch.vue'
import type { TableStatus } from '@/api/types'
import { STATUS_COLOR } from '@/lib/status'

const { t } = useI18n()

/** A small, static floor: the product explained without a sentence. */
const tables: {
  x: number
  y: number
  w: number
  h: number
  s: TableStatus
  n: string
  round?: boolean
}[] = [
  { x: 40, y: 40, w: 90, h: 70, s: 'free', n: 'T01' },
  { x: 160, y: 40, w: 90, h: 70, s: 'serving', n: 'T02' },
  { x: 280, y: 40, w: 90, h: 70, s: 'waiting', n: 'T03' },
  { x: 40, y: 150, w: 90, h: 90, s: 'seated', n: 'T04' },
  { x: 160, y: 150, w: 90, h: 90, s: 'cleaning', n: 'T05' },
  { x: 280, y: 150, w: 90, h: 90, s: 'free', n: 'T06' },
  { x: 60, y: 285, w: 56, h: 56, s: 'serving', n: 'B1', round: true },
  { x: 150, y: 285, w: 56, h: 56, s: 'free', n: 'B2', round: true },
  { x: 240, y: 280, w: 130, h: 66, s: 'unknown', n: 'T07' },
]
const legend: TableStatus[] = ['free', 'seated', 'waiting', 'serving', 'cleaning']
</script>

<template>
  <div
    data-testid="layout-auth"
    class="grid min-h-dvh lg:grid-cols-[minmax(0,1fr)_minmax(0,1.05fr)]"
  >
    <div class="flex flex-col px-5 py-6 sm:px-10">
      <header class="flex items-center justify-between">
        <BrandMark />
        <LocaleSwitch />
      </header>
      <main id="main" class="flex flex-1 items-center justify-center py-10">
        <div class="w-full max-w-[420px]">
          <RouterView />
        </div>
      </main>
    </div>

    <aside
      class="relative hidden overflow-hidden bg-[#082a25] text-[#E8F1EC] lg:flex lg:flex-col lg:justify-between lg:p-12"
    >
      <p class="max-w-md text-[34px] leading-[40px] font-extrabold tracking-[-0.03em]">
        {{ t('auth.loginSubtitle') }}
      </p>

      <svg
        viewBox="0 0 410 380"
        class="mx-auto my-8 w-full max-w-[520px]"
        role="img"
        :aria-label="t('hall.legend')"
      >
        <defs>
          <pattern id="auth-dots" width="20" height="20" patternUnits="userSpaceOnUse">
            <circle cx="1" cy="1" r="1" fill="rgba(160,210,195,0.16)" />
          </pattern>
        </defs>
        <rect x="0" y="0" width="410" height="380" rx="24" fill="#0d3830" />
        <rect x="0" y="0" width="410" height="380" rx="24" fill="url(#auth-dots)" />
        <g v-for="tb in tables" :key="tb.n" :class="tb.s === 'waiting' ? 'animate-pulse-wait' : ''">
          <rect
            :x="tb.x"
            :y="tb.y"
            :width="tb.w"
            :height="tb.h"
            :rx="tb.round ? tb.w / 2 : 16"
            :fill="STATUS_COLOR[tb.s]"
            :fill-opacity="tb.s === 'unknown' ? 0.55 : 0.92"
          />
          <text
            :x="tb.x + tb.w / 2"
            :y="tb.y + tb.h / 2 + 5"
            text-anchor="middle"
            font-size="17"
            font-weight="800"
            fill="#fff"
          >
            {{ tb.n }}
          </text>
        </g>
        <rect
          x="276"
          y="146"
          width="98"
          height="98"
          rx="15"
          fill="none"
          stroke="#A855F7"
          stroke-width="2.5"
          stroke-dasharray="6 5"
        />
      </svg>

      <ul class="flex flex-wrap gap-x-5 gap-y-2 text-small text-[#a9c8bd]">
        <li v-for="s in legend" :key="s" class="inline-flex items-center gap-2">
          <span class="size-2.5 rounded-full" :style="{ background: STATUS_COLOR[s] }" />
          {{ t(`hall.status.${s}`) }}
        </li>
      </ul>
    </aside>
  </div>
</template>
