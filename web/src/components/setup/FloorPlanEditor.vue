<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { fieldErrors, toApiError } from '@/api/errors'
import type { Layout, Table, TableKind, ZoneType } from '@/api/types'
import { tablesApi, zonesApi } from '@/api/venues'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import Select from '@/components/ui/Select.vue'
import { useHistory } from '@/composables/useHistory'
import {
  clamp,
  findFreeSpot,
  GRID,
  nextTableNumber,
  normalizeLayout,
  PLAN_SIZE,
  snap,
} from '@/lib/geometry'
import { layoutTransform, seatDots, tablePath } from '@/lib/tableShape'
import { useSetupStore } from '@/stores/setup'
import { useUiStore } from '@/stores/ui'

/**
 * Step 3: the hall plan. A 1000x1000 canvas on a 10-unit grid: add tables (button or double click),
 * drag, resize and rotate with handles, edit number/seats/kind/zone, undo/redo (Ctrl+Z / Ctrl+Y),
 * save through `bulk-layout` (05 §3.6).
 */
const props = defineProps<{ venueId: number }>()
const { t } = useI18n()
const setup = useSetupStore()
const ui = useUiStore()

interface EditorTable {
  key: string
  id: number | null
  number: string
  seats: number
  kind: TableKind
  zone_id: number | null
  layout: Layout
  error?: string
}
interface Doc {
  items: EditorTable[]
  removed: number[]
}

const doc = ref<Doc>({ items: [], removed: [] })
const history = useHistory(doc)
const selectedKey = ref<string | null>(null)
const svg = ref<SVGSVGElement | null>(null)
const saving = ref(false)
const formError = ref<string | null>(null)
let seq = 0

const selected = computed(() => doc.value.items.find((i) => i.key === selectedKey.value) ?? null)
const kinds = computed(() => [
  { value: 'table' as TableKind, label: t('setup.step3.kinds.table') },
  { value: 'bar' as TableKind, label: t('setup.step3.kinds.bar') },
  { value: 'sofa' as TableKind, label: t('setup.step3.kinds.sofa') },
])
const zoneOptions = computed(() => [
  { value: null as number | null, label: t('setup.step3.noZone') },
  ...setup.zones.map((z) => ({ value: z.id as number | null, label: z.name })),
])
const zoneTypes = computed(() => [
  { value: 'hall' as ZoneType, label: t('setup.step3.zoneTypes.hall') },
  { value: 'terrace' as ZoneType, label: t('setup.step3.zoneTypes.terrace') },
  { value: 'bar' as ZoneType, label: t('setup.step3.zoneTypes.bar') },
])

function fromServer(tbl: Table): EditorTable {
  return {
    key: `s${tbl.id}`,
    id: tbl.id,
    number: tbl.number,
    seats: tbl.seats,
    kind: tbl.kind,
    zone_id: tbl.zone_id,
    layout: { ...tbl.layout },
  }
}

function resetFromServer(): void {
  doc.value = {
    items: setup.tables.filter((x) => x.is_active !== false).map(fromServer),
    removed: [],
  }
  selectedKey.value = null
  history.reset()
}
onMounted(resetFromServer)
watch(() => setup.venueId, resetFromServer)

const baseline = computed(() => JSON.stringify(setup.tables.map(fromServer).map(strip)))
function strip(i: EditorTable) {
  return {
    id: i.id,
    number: i.number,
    seats: i.seats,
    kind: i.kind,
    zone_id: i.zone_id,
    layout: i.layout,
  }
}
const dirty = computed(
  () =>
    doc.value.removed.length > 0 || JSON.stringify(doc.value.items.map(strip)) !== baseline.value,
)

/* ------------------------------ geometry from the pointer ------------------------------ */

function toPlan(e: { clientX: number; clientY: number }): { x: number; y: number } {
  const el = svg.value
  if (!el) return { x: 0, y: 0 }
  const ctm = el.getScreenCTM()
  if (!ctm) return { x: 0, y: 0 }
  const p = new DOMPoint(e.clientX, e.clientY).matrixTransform(ctm.inverse())
  return { x: p.x, y: p.y }
}

type Gesture =
  | { kind: 'move'; key: string; start: Layout; from: { x: number; y: number } }
  | { kind: 'resize'; key: string; start: Layout; sx: 1 | -1; sy: 1 | -1 }
  | { kind: 'rotate'; key: string }
let gesture: Gesture | null = null

function rotate(v: { x: number; y: number }, deg: number): { x: number; y: number } {
  const r = (deg * Math.PI) / 180
  return { x: v.x * Math.cos(r) - v.y * Math.sin(r), y: v.x * Math.sin(r) + v.y * Math.cos(r) }
}

function onItemDown(e: PointerEvent, item: EditorTable): void {
  selectedKey.value = item.key
  gesture = { kind: 'move', key: item.key, start: { ...item.layout }, from: toPlan(e) }
  svg.value?.setPointerCapture(e.pointerId)
  e.stopPropagation()
}
function onHandleDown(e: PointerEvent, item: EditorTable, sx: 1 | -1, sy: 1 | -1): void {
  gesture = { kind: 'resize', key: item.key, start: { ...item.layout }, sx, sy }
  svg.value?.setPointerCapture(e.pointerId)
  e.stopPropagation()
}
function onRotateDown(e: PointerEvent, item: EditorTable): void {
  gesture = { kind: 'rotate', key: item.key }
  svg.value?.setPointerCapture(e.pointerId)
  e.stopPropagation()
}

function onMove(e: PointerEvent): void {
  if (!gesture) return
  const item = doc.value.items.find((i) => i.key === gesture!.key)
  if (!item) return
  const p = toPlan(e)
  if (gesture.kind === 'move') {
    const g = gesture
    item.layout = normalizeLayout({
      ...g.start,
      x: g.start.x + (p.x - g.from.x),
      y: g.start.y + (p.y - g.from.y),
    })
  } else if (gesture.kind === 'resize') {
    // keep the opposite corner fixed in the plan while the dragged corner follows the pointer
    const s = gesture.start
    const c = { x: s.x + s.w / 2, y: s.y + s.h / 2 }
    const opp = {
      x: c.x + rotate({ x: (-gesture.sx * s.w) / 2, y: (-gesture.sy * s.h) / 2 }, s.rotation).x,
      y: c.y + rotate({ x: (-gesture.sx * s.w) / 2, y: (-gesture.sy * s.h) / 2 }, s.rotation).y,
    }
    const d = rotate({ x: p.x - opp.x, y: p.y - opp.y }, -s.rotation)
    const w = clamp(snap(gesture.sx * d.x), GRID * 3, PLAN_SIZE)
    const h = clamp(snap(gesture.sy * d.y), GRID * 3, PLAN_SIZE)
    const shift = rotate({ x: (gesture.sx * w) / 2, y: (gesture.sy * h) / 2 }, s.rotation)
    const nc = { x: opp.x + shift.x, y: opp.y + shift.y }
    item.layout = normalizeLayout({ x: nc.x - w / 2, y: nc.y - h / 2, w, h, rotation: s.rotation })
  } else {
    const l = item.layout
    const cx = l.x + l.w / 2
    const cy = l.y + l.h / 2
    const deg = (Math.atan2(p.y - cy, p.x - cx) * 180) / Math.PI + 90
    item.layout = { ...l, rotation: (((Math.round(deg / 15) * 15) % 360) + 360) % 360 }
  }
}
function onUp(): void {
  if (gesture) history.commit()
  gesture = null
}

/* ------------------------------ operations ------------------------------ */

function add(at?: { x: number; y: number }): void {
  const taken = doc.value.items.map((i) => i.number)
  const base = { w: 80, h: 80 }
  const spot = at
    ? {
        x: clamp(snap(at.x - base.w / 2), 0, PLAN_SIZE - base.w),
        y: clamp(snap(at.y - base.h / 2), 0, PLAN_SIZE - base.h),
      }
    : findFreeSpot(
        doc.value.items.map((i) => i.layout),
        base.w,
        base.h,
      )
  const item: EditorTable = {
    key: `n${++seq}`,
    id: null,
    number: nextTableNumber(taken),
    seats: 4,
    kind: 'table',
    zone_id: setup.zones[0]?.id ?? null,
    layout: normalizeLayout({ ...spot, ...base, rotation: 0 }),
  }
  doc.value.items.push(item)
  selectedKey.value = item.key
  history.commit()
}

function removeSelected(): void {
  const item = selected.value
  if (!item) return
  if (item.id !== null) doc.value.removed.push(item.id)
  doc.value.items = doc.value.items.filter((i) => i.key !== item.key)
  selectedKey.value = null
  history.commit()
}

function onCanvasDblClick(e: MouseEvent): void {
  add(toPlan(e))
}

function onKey(e: KeyboardEvent): void {
  const mod = e.ctrlKey || e.metaKey
  const target = e.target as HTMLElement
  if (['INPUT', 'SELECT', 'TEXTAREA'].includes(target.tagName)) return
  if (mod && e.key.toLowerCase() === 'z') {
    e.preventDefault()
    if (e.shiftKey) history.redo()
    else history.undo()
    return
  }
  if (mod && e.key.toLowerCase() === 'y') {
    e.preventDefault()
    history.redo()
    return
  }
  const item = selected.value
  if (!item) return
  const step = e.shiftKey ? GRID * 5 : GRID
  const move: Record<string, [number, number]> = {
    ArrowLeft: [-step, 0],
    ArrowRight: [step, 0],
    ArrowUp: [0, -step],
    ArrowDown: [0, step],
  }
  if (move[e.key]) {
    e.preventDefault()
    item.layout = normalizeLayout({
      ...item.layout,
      x: item.layout.x + move[e.key][0],
      y: item.layout.y + move[e.key][1],
    })
    history.commit()
  } else if (e.key === 'Delete' || e.key === 'Backspace') {
    e.preventDefault()
    removeSelected()
  } else if (e.key.toLowerCase() === 'r') {
    item.layout = { ...item.layout, rotation: (item.layout.rotation + 15) % 360 }
    history.commit()
  } else if (e.key === 'Escape') {
    selectedKey.value = null
  }
}

function patchSelected<K extends keyof EditorTable>(key: K, value: EditorTable[K]): void {
  const item = selected.value
  if (!item) return
  item[key] = value
  item.error = undefined
}

/* ------------------------------ zones ------------------------------ */

const newZone = ref({ name: '', type: 'hall' as ZoneType })
const zoneError = ref<string | null>(null)
async function addZone(): Promise<void> {
  zoneError.value = null
  const name = newZone.value.name.trim()
  if (!name) return
  try {
    await zonesApi.create(props.venueId, {
      name,
      type: newZone.value.type,
      sort: setup.zones.length,
    })
    newZone.value.name = ''
    await setup.refreshTables()
  } catch (e) {
    const err = toApiError(e)
    zoneError.value = fieldErrors(err).name ?? err.message ?? t('errors.server_error')
  }
}
async function removeZone(id: number): Promise<void> {
  try {
    await zonesApi.remove(id)
    for (const i of doc.value.items) if (i.zone_id === id) i.zone_id = null
    await setup.refreshTables()
  } catch (e) {
    ui.toast(toApiError(e).message || t('errors.server_error'), 'error')
  }
}

/* ------------------------------ save ------------------------------ */

function validate(): boolean {
  let ok = true
  const seen = new Set<string>()
  for (const i of doc.value.items) {
    i.error = undefined
    const n = i.number.trim()
    if (!n) {
      i.error = t('validation.required')
      ok = false
    } else if (seen.has(n.toLowerCase())) {
      i.error = t('setup.step3.duplicateNumber')
      ok = false
    }
    seen.add(n.toLowerCase())
  }
  return ok
}

async function save(): Promise<void> {
  formError.value = null
  if (!validate()) {
    formError.value = t('setup.step3.fixErrors')
    selectedKey.value = doc.value.items.find((i) => i.error)?.key ?? selectedKey.value
    return
  }
  saving.value = true
  try {
    for (const id of doc.value.removed) await tablesApi.remove(id)
    const server = new Map(setup.tables.map((x) => [x.id, x]))
    const bulk: { id: number; layout: Layout }[] = []
    for (const item of doc.value.items) {
      try {
        if (item.id === null) {
          const created = await tablesApi.create(props.venueId, {
            number: item.number.trim(),
            seats: item.seats,
            kind: item.kind,
            zone_id: item.zone_id,
            layout: item.layout,
          })
          item.id = created.id
          continue
        }
        const old = server.get(item.id)
        if (!old) continue
        const attrs: Partial<Table> = {}
        if (old.number !== item.number.trim()) attrs.number = item.number.trim()
        if (old.seats !== item.seats) attrs.seats = item.seats
        if (old.kind !== item.kind) attrs.kind = item.kind
        if (old.zone_id !== item.zone_id) attrs.zone_id = item.zone_id
        if (Object.keys(attrs).length) await tablesApi.update(item.id, attrs)
        if (JSON.stringify(old.layout) !== JSON.stringify(item.layout))
          bulk.push({ id: item.id, layout: item.layout })
      } catch (e) {
        const err = toApiError(e)
        if (err.status === 422) {
          item.error = fieldErrors(err).number ?? Object.values(fieldErrors(err))[0] ?? err.message
          selectedKey.value = item.key
          formError.value = t('setup.step3.fixErrors')
          return
        }
        throw e
      }
    }
    if (bulk.length) await tablesApi.bulkLayout(props.venueId, bulk)
    await setup.refreshTables()
    resetFromServer()
    ui.toast(t('setup.step3.saved'), 'success')
  } catch (e) {
    const err = toApiError(e)
    if (err.status !== 402) formError.value = err.message || t('errors.server_error')
    await setup.refreshTables().catch(() => undefined)
  } finally {
    saving.value = false
  }
}

const HANDLES: { sx: 1 | -1; sy: 1 | -1; cursor: string }[] = [
  { sx: -1, sy: -1, cursor: 'nwse-resize' },
  { sx: 1, sy: -1, cursor: 'nesw-resize' },
  { sx: 1, sy: 1, cursor: 'nwse-resize' },
  { sx: -1, sy: 1, cursor: 'nesw-resize' },
]
</script>

<template>
  <div class="grid gap-5 xl:grid-cols-[minmax(0,1fr)_320px]" @keydown="onKey">
    <section class="flex min-w-0 flex-col gap-3">
      <div class="flex flex-wrap items-center gap-2">
        <Button variant="primary" icon="plus" data-testid="floorplan-add-table" @click="add()">
          {{ t('setup.step3.addTable') }}
        </Button>
        <div class="flex gap-1" role="group" :aria-label="t('setup.step3.history')">
          <Button
            variant="ghost"
            size="sm"
            icon="undo"
            :disabled="!history.canUndo.value"
            :aria-label="t('setup.step3.undo')"
            :title="`${t('setup.step3.undo')} (Ctrl+Z)`"
            data-testid="floorplan-undo"
            @click="history.undo()"
          />
          <Button
            variant="ghost"
            size="sm"
            icon="redo"
            :disabled="!history.canRedo.value"
            :aria-label="t('setup.step3.redo')"
            :title="`${t('setup.step3.redo')} (Ctrl+Y)`"
            data-testid="floorplan-redo"
            @click="history.redo()"
          />
        </div>
        <span class="text-small text-[var(--muted)]">{{
          t('setup.step3.gridHint', { n: GRID })
        }}</span>
        <Button
          class="ml-auto"
          variant="primary"
          icon="check"
          :loading="saving"
          :disabled="!dirty"
          data-testid="floorplan-save"
          @click="save"
        >
          {{ t('common.save') }}
        </Button>
      </div>

      <p
        v-if="formError"
        role="alert"
        class="rounded-lg bg-red-500/10 px-3 py-2 text-body text-red-700 dark:text-red-300"
      >
        {{ formError }}
      </p>

      <div class="hv-surface overflow-hidden p-0">
        <svg
          ref="svg"
          viewBox="0 0 1000 1000"
          class="block aspect-square max-h-[72vh] w-full touch-none select-none"
          role="application"
          :aria-label="t('setup.step3.canvas')"
          data-testid="floorplan-canvas"
          @pointermove="onMove"
          @pointerup="onUp"
          @pointercancel="onUp"
          @pointerdown.self="selectedKey = null"
          @dblclick.self="onCanvasDblClick"
        >
          <defs>
            <pattern id="fp-grid" width="10" height="10" patternUnits="userSpaceOnUse">
              <circle cx="0.5" cy="0.5" r="0.7" fill="var(--grid-dot)" />
            </pattern>
            <pattern id="fp-major" width="100" height="100" patternUnits="userSpaceOnUse">
              <path d="M100 0H0V100" fill="none" stroke="var(--line)" stroke-width="1" />
            </pattern>
          </defs>
          <rect
            width="1000"
            height="1000"
            fill="var(--surface)"
            @pointerdown="selectedKey = null"
            @dblclick="onCanvasDblClick"
          />
          <rect width="1000" height="1000" fill="url(#fp-major)" pointer-events="none" />
          <rect width="1000" height="1000" fill="url(#fp-grid)" pointer-events="none" />

          <g
            v-for="item in doc.items"
            :key="item.key"
            :transform="layoutTransform(item.layout)"
            class="cursor-grab outline-none active:cursor-grabbing"
            tabindex="0"
            role="button"
            :aria-label="t('setup.step3.tableLabel', { n: item.number, seats: item.seats })"
            :aria-pressed="item.key === selectedKey"
            :data-testid="`fp-table-${item.number}`"
            @pointerdown="onItemDown($event, item)"
            @focus="selectedKey = item.key"
          >
            <circle
              v-for="(d, i) in seatDots(item.seats, item.layout.w, item.layout.h)"
              :key="i"
              :cx="d.x"
              :cy="d.y"
              r="5"
              fill="var(--line-strong)"
            />
            <path
              :d="tablePath(item.kind, item.layout.w, item.layout.h)"
              :fill="item.error ? 'rgba(239,68,68,0.16)' : 'var(--surface-2)'"
              :stroke="
                item.key === selectedKey ? '#F59E0B' : item.error ? '#EF4444' : 'var(--line-strong)'
              "
              :stroke-width="item.key === selectedKey ? 3 : 2"
            />
            <g :transform="`rotate(${-item.layout.rotation})`" pointer-events="none">
              <text
                text-anchor="middle"
                :y="item.seats ? -2 : 6"
                font-size="22"
                font-weight="600"
                fill="var(--ink)"
              >
                {{ item.number }}
              </text>
              <text text-anchor="middle" y="20" font-size="14" fill="var(--muted)">
                {{ item.seats }}
              </text>
            </g>
          </g>

          <!-- handles for the selected table -->
          <g v-if="selected" :transform="layoutTransform(selected.layout)" data-testid="fp-handles">
            <line
              :x1="0"
              :y1="-selected.layout.h / 2"
              :x2="0"
              :y2="-selected.layout.h / 2 - 28"
              stroke="#F59E0B"
              stroke-width="2"
              pointer-events="none"
            />
            <circle
              :cx="0"
              :cy="-selected.layout.h / 2 - 28"
              r="9"
              fill="var(--surface)"
              stroke="#F59E0B"
              stroke-width="3"
              class="cursor-grab"
              data-testid="fp-rotate"
              @pointerdown="onRotateDown($event, selected)"
            />
            <rect
              v-for="h in HANDLES"
              :key="`${h.sx}${h.sy}`"
              :x="(h.sx * selected.layout.w) / 2 - 8"
              :y="(h.sy * selected.layout.h) / 2 - 8"
              width="16"
              height="16"
              rx="4"
              fill="var(--surface)"
              stroke="#F59E0B"
              stroke-width="3"
              :style="{ cursor: h.cursor }"
              data-testid="fp-resize"
              @pointerdown="onHandleDown($event, selected, h.sx, h.sy)"
            />
          </g>
        </svg>
      </div>
      <p class="text-small text-[var(--muted)]">{{ t('setup.step3.hint') }}</p>
    </section>

    <aside class="flex flex-col gap-4">
      <section class="hv-surface p-4" :aria-label="t('setup.step3.properties')">
        <h3 class="font-semibold">{{ t('setup.step3.properties') }}</h3>
        <p v-if="!selected" class="mt-2 text-body text-[var(--muted)]">
          {{ t('setup.step3.selectHint') }}
        </p>
        <form v-else class="mt-3 flex flex-col gap-3" novalidate @submit.prevent>
          <Input
            :model-value="selected.number"
            :label="t('setup.step3.number')"
            :error="selected.error"
            testid="fp-number"
            @update:model-value="patchSelected('number', String($event ?? ''))"
            @change="history.commit()"
          />
          <Input
            :model-value="selected.seats"
            :label="t('setup.step3.seats')"
            type="number"
            :min="1"
            :max="30"
            testid="fp-seats"
            @update:model-value="patchSelected('seats', clamp(Number($event) || 1, 1, 30))"
            @change="history.commit()"
          />
          <Select
            :model-value="selected.kind"
            :label="t('setup.step3.kind')"
            :options="kinds"
            testid="fp-kind"
            @update:model-value="
              (v) => {
                patchSelected('kind', v as TableKind)
                history.commit()
              }
            "
          />
          <Select
            :model-value="selected.zone_id"
            :label="t('setup.step3.zone')"
            :options="zoneOptions"
            testid="fp-zone"
            @update:model-value="
              (v) => {
                patchSelected('zone_id', v as number | null)
                history.commit()
              }
            "
          />
          <Button variant="danger" icon="trash" data-testid="fp-delete" @click="removeSelected">
            {{ t('common.delete') }}
          </Button>
        </form>
      </section>

      <section class="hv-surface p-4" :aria-label="t('setup.step3.zones')">
        <h3 class="font-semibold">{{ t('setup.step3.zones') }}</h3>
        <ul class="mt-2 flex flex-col gap-1">
          <li
            v-for="z in setup.zones"
            :key="z.id"
            class="flex items-center gap-2 rounded-lg px-2 py-1.5 hover:bg-[var(--surface-2)]"
          >
            <Icon name="floor" :size="16" class="text-[var(--muted)]" />
            <span class="flex-1 truncate">{{ z.name }}</span>
            <span class="text-small text-[var(--muted)]">{{
              t(`setup.step3.zoneTypes.${z.type}`)
            }}</span>
            <button
              type="button"
              class="rounded p-1 text-[var(--muted)] hover:text-red-600"
              :aria-label="t('common.delete')"
              @click="removeZone(z.id)"
            >
              <Icon name="x" :size="16" />
            </button>
          </li>
        </ul>
        <form class="mt-3 flex flex-col gap-2" novalidate @submit.prevent="addZone">
          <Input
            v-model="newZone.name"
            :placeholder="t('setup.step3.zoneName')"
            :error="zoneError ?? undefined"
            testid="zone-name"
          />
          <div class="flex gap-2">
            <Select
              v-model="newZone.type"
              :options="zoneTypes"
              size="sm"
              class="flex-1"
              testid="zone-type"
            />
            <Button size="sm" type="submit" icon="plus" data-testid="zone-add">{{
              t('common.add')
            }}</Button>
          </div>
        </form>
      </section>
    </aside>
  </div>
</template>
