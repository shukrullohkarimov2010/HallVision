<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import type { Camera, Roi, Table } from '@/api/types'
import { camerasApi } from '@/api/venues'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Icon from '@/components/ui/Icon.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { useVenueTime } from '@/composables/useVenueTime'
import { STATUS_COLOR, STATUS_ICON, STATUS_INK } from '@/lib/status'

/**
 * The real hall as the camera sees it (a feature on top of the spec, see DECISIONS): the latest still frame of
 * a camera, faces blurred on the device, with every marked table outlined and tagged in its live status.
 * No video stream leaves the venue: the frame is refreshed by asking the device for a new snapshot.
 */
const props = defineProps<{ venueId: number; tables: Table[]; selectedId?: number | null }>()
const emit = defineEmits<{ select: [table: Table] }>()
const { t } = useI18n()
const { time } = useVenueTime()

/** Seconds between two requests for a fresh frame while the view is open and the tab is visible. */
const REFRESH_SEC = 45

const cameras = ref<Camera[]>([])
const cameraId = ref<number | null>(null)
const rois = ref<Record<number, Roi[]>>({})
const frame = ref<{ url: string; takenAt: string | null } | null>(null)
const loading = ref(true)
const refreshing = ref(false)
const failed = ref(false)
let stopped = false
let timer: ReturnType<typeof setInterval> | undefined

const camera = computed(() => cameras.value.find((c) => c.id === cameraId.value) ?? null)
const camRois = computed(() => (cameraId.value ? (rois.value[cameraId.value] ?? []) : []))
const byId = computed(() => new Map(props.tables.map((tb) => [tb.id, tb])))
const ratio = computed(() => {
  const r = camera.value?.resolution
  return r?.w && r?.h ? `${r.w} / ${r.h}` : '16 / 9'
})

interface Marker {
  table: Table
  points: string
  cx: number
  cy: number
}
const markers = computed<Marker[]>(() => {
  const out: Marker[] = []
  for (const r of camRois.value) {
    const table = byId.value.get(r.table_id)
    if (!table || r.polygon.length < 3) continue
    const cx = r.polygon.reduce((s, p) => s + p[0], 0) / r.polygon.length
    const cy = r.polygon.reduce((s, p) => s + p[1], 0) / r.polygon.length
    out.push({ table, points: r.polygon.map((p) => `${p[0]},${p[1]}`).join(' '), cx, cy })
  }
  return out
})

async function loadFrame(): Promise<string | null> {
  const id = cameraId.value
  if (!id) return null
  try {
    const s = await camerasApi.snapshot(id)
    if (cameraId.value === id) frame.value = { url: s.url, takenAt: s.taken_at }
    return s.taken_at
  } catch {
    // 404: the device has not sent a frame yet
    return null
  }
}

async function selectCamera(id: number): Promise<void> {
  cameraId.value = id
  frame.value = null
  if (!rois.value[id]) {
    try {
      rois.value = { ...rois.value, [id]: await camerasApi.rois(id) }
    } catch {
      rois.value = { ...rois.value, [id]: [] }
    }
  }
  await loadFrame()
}

/** Ask the device for a new snapshot and wait (a few seconds) until a frame newer than the shown one arrives. */
async function refresh(): Promise<void> {
  const id = cameraId.value
  if (!id || refreshing.value) return
  refreshing.value = true
  failed.value = false
  const before = frame.value?.takenAt ?? null
  try {
    await camerasApi.requestSnapshot(id)
    for (let i = 0; i < 8 && !stopped && cameraId.value === id; i++) {
      await new Promise((r) => setTimeout(r, 3000))
      const at = await loadFrame()
      if (at && at !== before) return
    }
    failed.value = !frame.value
  } catch {
    failed.value = true
  } finally {
    refreshing.value = false
  }
}

function tick(): void {
  if (document.visibilityState === 'visible' && camera.value?.status !== 'offline') void refresh()
}

onMounted(async () => {
  try {
    cameras.value = await camerasApi.list(props.venueId)
    const first = cameras.value[0]
    if (first) await selectCamera(first.id)
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
  timer = setInterval(tick, REFRESH_SEC * 1000)
})
onBeforeUnmount(() => {
  stopped = true
  clearInterval(timer)
})
watch(cameraId, () => (failed.value = false))
</script>

<template>
  <div class="flex flex-col gap-3" data-testid="camera-view">
    <Skeleton v-if="loading" block height="420px" />

    <EmptyState
      v-else-if="!cameras.length"
      :title="t('hall.cameraNoCameras')"
      :text="t('hall.cameraNoCamerasText')"
      icon="video"
    >
      <RouterLink :to="`/venues/${venueId}/setup`"
        ><Button variant="primary">{{ t('hall.toSetup') }}</Button></RouterLink
      >
    </EmptyState>

    <template v-else>
      <div class="flex flex-wrap items-center gap-2">
        <div v-if="cameras.length > 1" class="flex gap-1.5" role="tablist">
          <button
            v-for="c in cameras"
            :key="c.id"
            type="button"
            role="tab"
            :aria-selected="c.id === cameraId"
            class="inline-flex h-9 items-center rounded-[10px] px-3.5 text-small font-semibold transition-colors"
            :class="
              c.id === cameraId
                ? 'bg-[var(--ink)] text-[var(--bg)]'
                : 'border border-[var(--line)] bg-[var(--surface)] text-[var(--ink-2)] hover:border-[var(--ink-2)]'
            "
            @click="selectCamera(c.id)"
          >
            {{ c.name }}
          </button>
        </div>
        <span v-else class="text-small font-semibold text-[var(--ink-2)]">{{ camera?.name }}</span>

        <span class="ml-auto text-small text-[var(--muted)]" data-testid="camera-frame-time">
          <template v-if="frame?.takenAt">
            {{ t('hall.cameraFrameAt', { time: time(frame.takenAt, true) }) }} ·
          </template>
          {{ t('hall.cameraEvery', { n: REFRESH_SEC }) }}
        </span>
        <Button
          size="sm"
          :loading="refreshing"
          icon="refresh"
          data-testid="camera-refresh"
          @click="refresh"
        >
          {{ refreshing ? t('hall.cameraRefreshing') : t('hall.cameraRefresh') }}
        </Button>
      </div>

      <p
        v-if="camera?.status === 'offline'"
        class="rounded-lg bg-amber/15 px-3 py-2 text-body text-amber-800 dark:text-amber-300"
        role="status"
      >
        {{ t('hall.cameraOffline') }}
      </p>
      <p v-if="failed" class="text-small text-red-600 dark:text-red-400" role="alert">
        {{ t('hall.cameraFailed') }}
      </p>

      <EmptyState
        v-if="camera && !camRois.length"
        :title="t('hall.cameraNoRois')"
        :text="t('hall.cameraNoRoisText')"
        icon="polygon"
      >
        <RouterLink :to="`/venues/${venueId}/setup`"
          ><Button variant="primary">{{ t('hall.toSetup') }}</Button></RouterLink
        >
      </EmptyState>

      <div
        v-else-if="!frame"
        class="hv-surface flex flex-col items-center gap-3 px-6 py-16 text-center"
      >
        <Icon name="video" :size="32" class="text-[var(--muted)]" />
        <h3 class="text-[17px] font-bold">{{ t('hall.cameraNone') }}</h3>
        <p class="max-w-sm text-[var(--muted)]">{{ t('hall.cameraNoneText') }}</p>
        <Button variant="primary" :loading="refreshing" @click="refresh">{{
          t('hall.cameraRequest')
        }}</Button>
      </div>

      <div
        v-else
        class="relative overflow-hidden rounded-[var(--radius-panel)] border border-[var(--line)] bg-black"
        :style="{ aspectRatio: ratio }"
      >
        <img
          :src="frame.url"
          :alt="t('hall.cameraAlt', { name: camera?.name ?? '' })"
          class="absolute inset-0 size-full object-fill"
          draggable="false"
        />
        <svg
          class="absolute inset-0 size-full"
          viewBox="0 0 1 1"
          preserveAspectRatio="none"
          aria-hidden="true"
        >
          <polygon
            v-for="m in markers"
            :key="m.table.id"
            :points="m.points"
            :style="{ fill: STATUS_COLOR[m.table.status], stroke: STATUS_COLOR[m.table.status] }"
            :fill-opacity="m.table.status === 'waiting' ? 0.38 : 0.22"
            stroke-width="3"
            vector-effect="non-scaling-stroke"
            :class="m.table.status === 'waiting' ? 'animate-pulse-wait' : ''"
          />
        </svg>
        <button
          v-for="m in markers"
          :key="m.table.id"
          type="button"
          class="absolute inline-flex -translate-x-1/2 -translate-y-1/2 items-center gap-1.5 rounded-full py-1 pr-2.5 pl-1.5 text-small font-bold shadow-lg ring-2 ring-white/70"
          :class="m.table.id === selectedId ? 'ring-4 ring-white' : ''"
          :style="{
            left: `${m.cx * 100}%`,
            top: `${m.cy * 100}%`,
            background: STATUS_COLOR[m.table.status],
            color: STATUS_INK[m.table.status],
          }"
          :aria-label="`${m.table.number}, ${t(`hall.status.${m.table.status}`)}`"
          :data-testid="`camera-table-${m.table.number}`"
          :data-status="m.table.status"
          @click="emit('select', m.table)"
        >
          <Icon :name="STATUS_ICON[m.table.status]" :size="15" />
          {{ m.table.number }}
        </button>
      </div>

      <p class="text-small text-[var(--muted)]">{{ t('hall.cameraPrivacy') }}</p>
    </template>
  </div>
</template>
