<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import AlertBanner from '@/components/hall/AlertBanner.vue'
import ConnectionIndicator from '@/components/hall/ConnectionIndicator.vue'
import FloorPlan from '@/components/hall/FloorPlan.vue'
import HallSummaryBar from '@/components/hall/HallSummaryBar.vue'
import StatusLegend from '@/components/hall/StatusLegend.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useClock } from '@/composables/useClock'
import { usePermissions } from '@/composables/usePermissions'
import { useVenueRealtime } from '@/composables/useVenueRealtime'
import { useVenueTime } from '@/composables/useVenueTime'
import { enableSound, playAlert, soundReady, soundSupported } from '@/lib/sound'
import { useHallStore } from '@/stores/hall'
import { useUiStore } from '@/stores/ui'
import { useVenueStore } from '@/stores/venue'
import { useWakeLock } from '@/composables/useWakeLock'

/**
 * Administrator's hall screen for a TV (05 §3.3): dark, large type, no navigation. Exit with a long
 * press, Screen Wake Lock keeps it awake, a chime plays on new alerts once sound was enabled by a click.
 */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const hall = useHallStore()
const ui = useUiStore()
const venues = useVenueStore()
const { can } = usePermissions()
const { now } = useClock()
const { time } = useVenueTime()
useWakeLock() // keeps the kiosk screen on while the page is visible

const venueId = computed(() => Number(route.params.venueId))
useVenueRealtime(venueId, {
  alerts: can('rules.manage', venueId.value),
  onAlert: () => ui.sound && playAlert(),
})

const soundOn = ref(ui.sound && soundReady())
async function toggleSound(): Promise<void> {
  if (ui.sound && soundOn.value) {
    ui.setSound(false)
    soundOn.value = false
    return
  }
  const ok = await enableSound()
  ui.setSound(ok)
  soundOn.value = ok
}

// a table turning "waiting" chimes too (also in polling mode and for hosts without the alerts channel)
watch(
  () => hall.active.filter((tb) => tb.status === 'waiting').map((tb) => tb.id),
  (ids, old) => {
    if (!hall.loaded || !old) return
    if (ids.some((id) => !old.includes(id)) && ui.sound) playAlert()
  },
)

/* long press to leave */
const HOLD_MS = 1500
const holding = ref(false)
let holdTimer: ReturnType<typeof setTimeout> | null = null
function holdStart(): void {
  holding.value = true
  holdTimer = setTimeout(() => {
    holding.value = false
    void router.push(`/venues/${venueId.value}/hall`)
  }, HOLD_MS)
}
function holdEnd(): void {
  holding.value = false
  if (holdTimer) clearTimeout(holdTimer)
  holdTimer = null
}

/* after a deployment old chunks disappear: reload instead of showing a broken screen */
function onPreloadError(e: Event): void {
  e.preventDefault()
  ui.toast(t('hall.kiosk.newVersion'), 'info')
  setTimeout(() => window.location.reload(), 1500)
}
onMounted(() => {
  void venues.load()
  window.addEventListener('vite:preloadError', onPreloadError)
})
onBeforeUnmount(() => {
  window.removeEventListener('vite:preloadError', onPreloadError)
  holdEnd()
})

const clock = computed(() => time(new Date(now.value).toISOString()))
const venueName = computed(() => venues.byId(venueId.value)?.name ?? '')
</script>

<template>
  <main class="flex min-h-dvh flex-col gap-4 p-5 lg:p-8" data-testid="hallscreen">
    <header class="flex flex-wrap items-center gap-x-6 gap-y-2">
      <div class="mr-auto flex min-w-0 flex-col">
        <h1 class="truncate text-[28px] leading-9 font-semibold tracking-[-0.01em]">
          {{ venueName }}
        </h1>
        <ConnectionIndicator />
      </div>
      <output
        class="tabular text-[44px] leading-none font-semibold"
        data-testid="hallscreen-clock"
        >{{ clock }}</output
      >
      <Button
        v-if="soundSupported()"
        size="lg"
        :variant="soundOn ? 'secondary' : 'primary'"
        :icon="soundOn ? 'volume' : 'volumeOff'"
        data-testid="hallscreen-sound"
        @click="toggleSound"
      >
        {{ soundOn ? t('hall.kiosk.soundOn') : t('hall.kiosk.enableSound') }}
      </Button>
      <button
        type="button"
        class="relative grid size-12 place-items-center overflow-hidden rounded-full border border-white/15 text-[#b6c8c0] hover:bg-white/5"
        :aria-label="t('hall.kiosk.exitHold')"
        :title="t('hall.kiosk.exitHold')"
        data-testid="hallscreen-exit"
        @pointerdown="holdStart"
        @pointerup="holdEnd"
        @pointerleave="holdEnd"
        @pointercancel="holdEnd"
        @keydown.enter.prevent="router.push(`/venues/${venueId}/hall`)"
      >
        <span
          v-if="holding"
          class="absolute inset-0 origin-left animate-[hold_1.5s_linear_forwards] bg-brand/40"
        />
        <Icon name="x" />
      </button>
    </header>

    <AlertBanner :now="now" large />

    <div v-if="!hall.loaded" class="grid flex-1 place-items-center text-[#8a9d94]" role="status">
      <span class="flex items-center gap-3 text-[18px]">
        <span
          class="size-5 animate-spin rounded-full border-2 border-current border-r-transparent"
        />
        {{ t('common.loading') }}
      </span>
    </div>
    <template v-else>
      <HallSummaryBar :now="now" large hide-empty />
      <section
        class="flex min-h-0 flex-1 items-center justify-center rounded-[var(--radius-panel)] bg-[#111e1a] p-4"
      >
        <FloorPlan
          :tables="hall.active"
          :now="now"
          :scale="1.45"
          dark
          class="max-h-[calc(100dvh-340px)]"
        />
      </section>
      <StatusLegend dark large />
    </template>
  </main>
</template>

<style>
@keyframes hold {
  from {
    transform: scaleX(0);
  }
  to {
    transform: scaleX(1);
  }
}
</style>
