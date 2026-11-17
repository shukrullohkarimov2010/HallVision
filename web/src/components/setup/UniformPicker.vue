<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { fieldErrors, toApiError } from '@/api/errors'
import type { HsvRange, StaffMode } from '@/api/types'
import { venuesApi } from '@/api/venues'
import Button from '@/components/ui/Button.vue'
import Select from '@/components/ui/Select.vue'
import { useSnapshot } from '@/composables/useSnapshot'
import { cvHsvToCss, hsvRangeAround, inHsvRange, rgbToCvHsv } from '@/lib/geometry'
import { useSetupStore } from '@/stores/setup'
import { useUiStore } from '@/stores/ui'

/**
 * Step 5: staff uniform colour. Click the uniform on the snapshot (eyedropper) to get an HSV range in the
 * OpenCV scale the edge agent uses (H 0..179), tune it with sliders, preview the mask, choose the staff
 * detection mode `uniform | app | both` (05 §3.6).
 */
const props = defineProps<{ venueId: number }>()
const { t } = useI18n()
const setup = useSetupStore()
const ui = useUiStore()

/** Plain deep copy: structuredClone throws a DataCloneError on Vue reactive proxies (pinia state, refs). */
const clone = <T,>(v: T): T => JSON.parse(JSON.stringify(v)) as T

const DEFAULT: HsvRange = { h: [100, 130], s: [80, 255], v: [40, 255] }
const mode = ref<StaffMode>('both')
const range = ref<HsvRange>(clone(DEFAULT))
const minRatio = ref(0.25)
const preview = ref(true)
const canvas = ref<HTMLCanvasElement | null>(null)
const cameraId = ref<number | null>(setup.cameras[0]?.id ?? null)
const saving = ref(false)
const formError = ref<string | null>(null)
const sampling = ref<'ok' | 'blocked' | 'none'>('none')
const picked = ref<[number, number, number] | null>(null)
const matchRatio = ref<number | null>(null)

const snap = useSnapshot(() => cameraId.value)
let image: HTMLImageElement | null = null
let frame: ImageData | null = null

const modes = computed(() => [
  {
    value: 'uniform' as StaffMode,
    label: t('setup.step5.modes.uniform'),
    hint: t('setup.step5.modeHints.uniform'),
  },
  {
    value: 'app' as StaffMode,
    label: t('setup.step5.modes.app'),
    hint: t('setup.step5.modeHints.app'),
  },
  {
    value: 'both' as StaffMode,
    label: t('setup.step5.modes.both'),
    hint: t('setup.step5.modeHints.both'),
  },
])
const cameraOptions = computed(() => setup.cameras.map((c) => ({ value: c.id, label: c.name })))
const usesColour = computed(() => mode.value !== 'app')

function loadFromSettings(): void {
  const s = setup.settings?.staff_detection
  if (!s) return
  mode.value = s.mode
  range.value = clone(s.uniform_hsv)
  minRatio.value = s.min_ratio
}

onMounted(() => {
  loadFromSettings()
  if (cameraId.value) void snap.loadExisting()
})
watch(cameraId, () => void snap.loadExisting())
watch(snap.url, (url) => url && void drawImage(url))

async function drawImage(url: string): Promise<void> {
  const load = (cors: boolean) =>
    new Promise<HTMLImageElement>((resolve, reject) => {
      const img = new Image()
      if (cors) img.crossOrigin = 'anonymous'
      img.onload = () => resolve(img)
      img.onerror = () => reject(new Error('image'))
      img.src = url
    })
  try {
    image = await load(true)
    sampling.value = 'ok'
  } catch {
    try {
      // the storage host sends no CORS headers: the picture still shows, but pixels cannot be read
      image = await load(false)
      sampling.value = 'blocked'
    } catch {
      image = null
      return
    }
  }
  await nextTick()
  const c = canvas.value
  if (!c || !image) return
  const scale = Math.min(1, 960 / image.naturalWidth)
  c.width = Math.round(image.naturalWidth * scale)
  c.height = Math.round(image.naturalHeight * scale)
  c.getContext('2d')?.drawImage(image, 0, 0, c.width, c.height)
  readFrame()
  paintMask()
}

function readFrame(): void {
  frame = null
  if (sampling.value !== 'ok' || !canvas.value) return
  try {
    frame =
      canvas.value.getContext('2d')?.getImageData(0, 0, canvas.value.width, canvas.value.height) ??
      null
  } catch {
    sampling.value = 'blocked'
  }
}

function paintMask(): void {
  const c = canvas.value
  const ctx = c?.getContext('2d')
  if (!c || !ctx || !image) return
  ctx.drawImage(image, 0, 0, c.width, c.height)
  if (!frame || !preview.value || !usesColour.value) {
    matchRatio.value = null
    return
  }
  const out = ctx.getImageData(0, 0, c.width, c.height)
  const d = frame.data
  let hits = 0
  const total = c.width * c.height
  for (let i = 0; i < d.length; i += 4) {
    if (inHsvRange(rgbToCvHsv(d[i], d[i + 1], d[i + 2]), range.value)) {
      hits++
      out.data[i] = 236
      out.data[i + 1] = 72
      out.data[i + 2] = 153
    } else {
      // dim everything that is not uniform
      out.data[i] = d[i] * 0.45
      out.data[i + 1] = d[i + 1] * 0.45
      out.data[i + 2] = d[i + 2] * 0.45
    }
  }
  ctx.putImageData(out, 0, 0)
  matchRatio.value = hits / total
}

let raf = 0
watch(
  [range, preview, mode],
  () => {
    cancelAnimationFrame(raf)
    raf = requestAnimationFrame(paintMask)
  },
  { deep: true },
)

/** Eyedropper: average of a 9x9 patch around the click, converted to the agent's HSV scale. */
function pick(e: MouseEvent): void {
  const c = canvas.value
  if (!c || !frame) return
  const rect = c.getBoundingClientRect()
  const x = Math.round(((e.clientX - rect.left) / rect.width) * c.width)
  const y = Math.round(((e.clientY - rect.top) / rect.height) * c.height)
  let r = 0
  let g = 0
  let b = 0
  let n = 0
  for (let dy = -4; dy <= 4; dy++)
    for (let dx = -4; dx <= 4; dx++) {
      const px = x + dx
      const py = y + dy
      if (px < 0 || py < 0 || px >= c.width || py >= c.height) continue
      const i = (py * c.width + px) * 4
      r += frame.data[i]
      g += frame.data[i + 1]
      b += frame.data[i + 2]
      n++
    }
  if (!n) return
  const hsv = rgbToCvHsv(r / n, g / n, b / n)
  picked.value = hsv
  const box = hsvRangeAround(hsv)
  range.value = { h: box.h, s: box.s, v: box.v }
}

function resetRange(): void {
  range.value = clone(DEFAULT)
}

function setRange(key: 'h' | 's' | 'v', idx: 0 | 1, value: number): void {
  const next = clone(range.value)
  next[key][idx] = value
  range.value = next
}

async function save(): Promise<void> {
  formError.value = null
  saving.value = true
  try {
    const res = await venuesApi.updateSettings(props.venueId, {
      staff_detection: { mode: mode.value, uniform_hsv: range.value, min_ratio: minRatio.value },
    })
    if (setup.settings && res) setup.settings = { ...setup.settings, ...res }
    ui.toast(t('setup.step5.saved'), 'success')
  } catch (e) {
    const err = toApiError(e)
    formError.value = Object.values(fieldErrors(err))[0] ?? err.message ?? t('errors.server_error')
  } finally {
    saving.value = false
  }
}

const SLIDERS = [
  { key: 'h' as const, max: 179 },
  { key: 's' as const, max: 255 },
  { key: 'v' as const, max: 255 },
]
const swatch = computed(() => {
  const mid = (a: [number, number]) =>
    a[0] <= a[1] ? (a[0] + a[1]) / 2 : ((a[0] + a[1] + 180) / 2) % 180
  return cvHsvToCss(
    mid(range.value.h),
    (range.value.s[0] + range.value.s[1]) / 2,
    (range.value.v[0] + range.value.v[1]) / 2,
  )
})
</script>

<template>
  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_340px]">
    <section class="flex min-w-0 flex-col gap-3">
      <fieldset class="grid gap-2 sm:grid-cols-3">
        <legend class="mb-1.5 text-small font-medium text-[var(--ink-2)]">
          {{ t('setup.step5.mode') }}
        </legend>
        <label
          v-for="m in modes"
          :key="m.value"
          class="flex cursor-pointer flex-col gap-0.5 rounded-[var(--radius-panel)] border p-3 transition-colors has-[:focus-visible]:outline-2 has-[:focus-visible]:outline-offset-2 has-[:focus-visible]:outline-[var(--focus)]"
          :class="
            mode === m.value
              ? 'border-brand bg-brand/10'
              : 'border-[var(--line)] hover:bg-[var(--surface-2)]'
          "
        >
          <input
            v-model="mode"
            type="radio"
            name="staff-mode"
            :value="m.value"
            class="sr-only"
            :data-testid="`staff-mode-${m.value}`"
          />
          <span class="font-medium">{{ m.label }}</span>
          <span class="text-small text-[var(--muted)]">{{ m.hint }}</span>
        </label>
      </fieldset>

      <template v-if="usesColour">
        <div v-if="cameraOptions.length > 1" class="max-w-xs">
          <Select
            v-model="cameraId"
            :label="t('setup.step5.camera')"
            :options="cameraOptions"
            size="sm"
          />
        </div>
        <div
          class="relative overflow-hidden rounded-[var(--radius-panel)] border border-[var(--line)] bg-[#0B1220]"
        >
          <canvas
            v-show="snap.url.value"
            ref="canvas"
            class="block w-full"
            :class="sampling === 'ok' ? 'cursor-crosshair' : ''"
            :aria-label="t('setup.step5.canvas')"
            role="img"
            data-testid="uniform-canvas"
            @click="pick"
          />
          <div
            v-if="!snap.url.value"
            class="grid aspect-video place-items-center p-6 text-center text-small text-[#8592ab]"
          >
            {{ cameraOptions.length ? t('setup.step2.noSnapshot') : t('setup.step5.noCamera') }}
          </div>
        </div>
        <p
          v-if="sampling === 'blocked'"
          class="rounded-lg bg-brand/10 px-3 py-2 text-small text-amber-800 dark:text-amber-300"
          role="status"
        >
          {{ t('setup.step5.blocked') }}
        </p>
        <p v-else-if="snap.url.value" class="text-small text-[var(--muted)]">
          {{ t('setup.step5.pickHint') }}
        </p>
      </template>
      <p
        v-else
        class="rounded-[var(--radius-panel)] border border-dashed border-[var(--line-strong)] p-6 text-body text-[var(--muted)]"
      >
        {{ t('setup.step5.appOnly') }}
      </p>
    </section>

    <aside v-if="usesColour" class="hv-surface flex h-fit flex-col gap-4 p-4">
      <div class="flex items-center gap-3">
        <span
          class="size-10 rounded-lg border border-[var(--line-strong)]"
          :style="{ background: swatch }"
        />
        <div>
          <p class="font-semibold">{{ t('setup.step5.range') }}</p>
          <p v-if="picked" class="tabular text-small text-[var(--muted)]">
            {{ t('setup.step5.picked', { h: picked[0], s: picked[1], v: picked[2] }) }}
          </p>
        </div>
      </div>

      <div v-for="s in SLIDERS" :key="s.key" class="flex flex-col gap-1.5">
        <p class="text-small font-medium text-[var(--ink-2)]">
          {{ t(`setup.step5.channels.${s.key}`) }}
          <span class="tabular text-[var(--muted)]"
            >{{ range[s.key][0] }}–{{ range[s.key][1] }}</span
          >
        </p>
        <div class="grid grid-cols-2 gap-3">
          <input
            type="range"
            min="0"
            :max="s.max"
            :value="range[s.key][0]"
            class="accent-[var(--focus)]"
            :aria-label="`${t(`setup.step5.channels.${s.key}`)} min`"
            :data-testid="`hsv-${s.key}-min`"
            @input="setRange(s.key, 0, Number(($event.target as HTMLInputElement).value))"
          />
          <input
            type="range"
            min="0"
            :max="s.max"
            :value="range[s.key][1]"
            class="accent-[var(--focus)]"
            :aria-label="`${t(`setup.step5.channels.${s.key}`)} max`"
            :data-testid="`hsv-${s.key}-max`"
            @input="setRange(s.key, 1, Number(($event.target as HTMLInputElement).value))"
          />
        </div>
      </div>

      <div class="flex flex-col gap-1.5">
        <p class="text-small font-medium text-[var(--ink-2)]">
          {{ t('setup.step5.minRatio') }}
          <span class="tabular text-[var(--muted)]">{{ Math.round(minRatio * 100) }}%</span>
        </p>
        <input
          v-model.number="minRatio"
          type="range"
          min="0.05"
          max="0.8"
          step="0.05"
          class="accent-[var(--focus)]"
          :aria-label="t('setup.step5.minRatio')"
        />
        <p class="text-small text-[var(--muted)]">{{ t('setup.step5.minRatioHint') }}</p>
      </div>

      <label class="flex items-center gap-2 text-body">
        <input
          v-model="preview"
          type="checkbox"
          class="size-4 accent-[var(--focus)]"
          :disabled="sampling !== 'ok'"
        />
        {{ t('setup.step5.preview') }}
        <span v-if="matchRatio !== null" class="tabular text-small text-[var(--muted)]">
          · {{ t('setup.step5.matched', { p: (matchRatio * 100).toFixed(1) }) }}
        </span>
      </label>
    </aside>

    <div class="flex flex-wrap items-center gap-3 xl:col-span-2">
      <Button
        variant="primary"
        icon="check"
        :loading="saving"
        data-testid="uniform-save"
        @click="save"
      >
        {{ t('common.save') }}
      </Button>
      <Button v-if="usesColour" variant="ghost" @click="resetRange">{{ t('common.reset') }}</Button>
      <p v-if="formError" role="alert" class="text-body text-red-600">{{ formError }}</p>
    </div>
  </div>
</template>
