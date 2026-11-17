<script setup lang="ts">
import { useElementSize } from '@vueuse/core'
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { fieldErrors, toApiError } from '@/api/errors'
import type { AreaType, Camera, CameraArea, Point, Roi } from '@/api/types'
import { camerasApi } from '@/api/venues'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import Select from '@/components/ui/Select.vue'
import { useHistory } from '@/composables/useHistory'
import { useSnapshot } from '@/composables/useSnapshot'
import {
  centroid,
  clamp,
  normalizePoint,
  polygonProblem,
  samePolygon,
  sideNormal,
} from '@/lib/geometry'
import { useSetupStore } from '@/stores/setup'
import { useUiStore } from '@/stores/ui'

/**
 * Step 4: ROI and areas on a camera snapshot (05 §3.6). Polygon tool (click vertices, double click / Enter to
 * finish, Esc to cancel), drag vertices, Del removes a vertex, mouse wheel zooms, validity is checked on every
 * change (>= 3 points, no self-intersections) and blocks saving. Coordinates are normalized to 0..1.
 */
const props = defineProps<{ camera: Camera }>()
const emit = defineEmits<{ saved: [] }>()
const { t } = useI18n()
const setup = useSetupStore()
const ui = useUiStore()

type Tool = 'select' | 'polygon' | 'entrance' | 'queue' | 'ignore'
interface RoiDraft {
  table_id: number
  polygon: Point[]
}
interface AreaDraft {
  id?: number
  type: AreaType
  name: string
  geometry: { p1: Point; p2: Point; in_side: 'left' | 'right' } | { polygon: Point[] }
}
interface Doc {
  rois: RoiDraft[]
  areas: AreaDraft[]
}
type Sel = { kind: 'roi' | 'area'; i: number } | null

const doc = ref<Doc>({ rois: [], areas: [] })
const saved = ref<Doc>({ rois: [], areas: [] })
const history = useHistory(doc)
const tool = ref<Tool>('select')
const drawing = ref<Point[]>([])
const hover = ref<Point | null>(null)
const sel = ref<Sel>(null)
const vertex = ref<number | null>(null)
const activeTable = ref<number | null>(null)
const saving = ref(false)
const loading = ref(true)
const formError = ref<string | null>(null)
const svg = ref<SVGSVGElement | null>(null)
const { width: svgWidth } = useElementSize(svg)

const snap = useSnapshot(() => props.camera.id)

/* ------------------------------ view (image size, zoom, pan) ------------------------------ */

const W = 1000
const aspect = ref(
  props.camera.resolution?.w && props.camera.resolution?.h
    ? props.camera.resolution.w / props.camera.resolution.h
    : 16 / 9,
)
const H = computed(() => W / aspect.value)
const view = ref({ x: 0, y: 0, k: 1 })
const viewBox = computed(
  () => `${view.value.x} ${view.value.y} ${W / view.value.k} ${H.value / view.value.k}`,
)
/** SVG units per screen pixel: keeps handles and strokes the same size at any zoom. */
const unit = computed(() => (svgWidth.value > 0 ? W / view.value.k / svgWidth.value : 1))

/** The frame decides the canvas aspect ratio: read it from the snapshot once it is available. */
watch(snap.url, (url) => {
  if (!url) return
  const probe = new Image()
  probe.onload = () => {
    if (probe.naturalWidth && probe.naturalHeight)
      aspect.value = probe.naturalWidth / probe.naturalHeight
  }
  probe.src = url
})

function clampView(): void {
  const v = view.value
  v.k = clamp(v.k, 1, 8)
  v.x = clamp(v.x, 0, W - W / v.k)
  v.y = clamp(v.y, 0, H.value - H.value / v.k)
}

function zoomBy(factor: number, at?: { x: number; y: number }): void {
  const v = view.value
  const p = at ?? { x: v.x + W / v.k / 2, y: v.y + H.value / v.k / 2 }
  const k = clamp(v.k * factor, 1, 8)
  // keep the point under the cursor fixed
  v.x = p.x - (p.x - v.x) * (v.k / k)
  v.y = p.y - (p.y - v.y) * (v.k / k)
  v.k = k
  clampView()
}

function onWheel(e: WheelEvent): void {
  e.preventDefault()
  zoomBy(e.deltaY < 0 ? 1.15 : 1 / 1.15, toSvg(e))
}

function toSvg(e: { clientX: number; clientY: number }): { x: number; y: number } {
  const el = svg.value
  const ctm = el?.getScreenCTM()
  if (!el || !ctm) return { x: 0, y: 0 }
  const p = new DOMPoint(e.clientX, e.clientY).matrixTransform(ctm.inverse())
  return { x: p.x, y: p.y }
}
function toNorm(e: { clientX: number; clientY: number }): Point {
  const p = toSvg(e)
  return normalizePoint(p.x, p.y, W, H.value)
}
const px = (p: Point): [number, number] => [p[0] * W, p[1] * H.value]
const pts = (poly: Point[]): string => poly.map((p) => px(p).join(',')).join(' ')

/* ------------------------------ load / dirty / validity ------------------------------ */

async function load(): Promise<void> {
  loading.value = true
  try {
    const [rois, areas] = await Promise.all([
      camerasApi.rois(props.camera.id),
      camerasApi.areas(props.camera.id),
    ])
    const d: Doc = {
      rois: rois.map((r) => ({
        table_id: r.table_id,
        polygon: r.polygon.map((p) => [p[0], p[1]] as Point),
      })),
      areas: areas.map((a) => ({
        id: a.id,
        type: a.type,
        name: a.name,
        geometry: JSON.parse(JSON.stringify(a.geometry)),
      })),
    }
    doc.value = d
    saved.value = JSON.parse(JSON.stringify(d))
    history.reset()
    activeTable.value = nextFreeTable()
  } catch {
    formError.value = t('errors.server_error')
  } finally {
    loading.value = false
  }
}
onMounted(() => {
  void load()
  void snap.loadExisting()
})
watch(
  () => props.camera.id,
  () => {
    void load()
    void snap.loadExisting()
  },
)

const dirty = computed(() => JSON.stringify(doc.value) !== JSON.stringify(saved.value))

function areaPolygon(a: AreaDraft): Point[] | null {
  return 'polygon' in a.geometry ? a.geometry.polygon : null
}

const roiProblems = computed(() =>
  doc.value.rois.map((r, i) => {
    const p = polygonProblem(r.polygon)
    if (p) return p
    return doc.value.rois.some((o, j) => j !== i && samePolygon(o.polygon, r.polygon))
      ? 'duplicate_roi'
      : null
  }),
)
const areaProblems = computed(() =>
  doc.value.areas.map((a) => {
    const poly = areaPolygon(a)
    if (poly) return polygonProblem(poly)
    const g = a.geometry as { p1: Point; p2: Point }
    return g.p1[0] === g.p2[0] && g.p1[1] === g.p2[1] ? 'duplicate' : null
  }),
)
const hasProblem = computed(
  () => roiProblems.value.some(Boolean) || areaProblems.value.some(Boolean),
)
const firstProblem = computed(
  () => roiProblems.value.find(Boolean) ?? areaProblems.value.find(Boolean) ?? null,
)

const tableOptions = computed(() =>
  setup.tables
    .filter((x) => x.is_active)
    .map((x) => ({
      value: x.id as number | null,
      label: `${x.number}${hasRoi(x.id) ? ' ✓' : ` · ${t('setup.step4.noRoiShort')}`}`,
    })),
)
function hasRoi(tableId: number): boolean {
  return doc.value.rois.some((r) => r.table_id === tableId)
}
function numberOf(tableId: number): string {
  return setup.tables.find((x) => x.id === tableId)?.number ?? `#${tableId}`
}
function nextFreeTable(): number | null {
  const withRoi = new Set(doc.value.rois.map((r) => r.table_id))
  for (const ids of Object.entries(setup.roiTables))
    if (Number(ids[0]) !== props.camera.id) ids[1].forEach((id) => withRoi.add(id))
  return setup.tables.find((x) => x.is_active && !withRoi.has(x.id))?.id ?? null
}
/** Tables with no ROI on any camera (this camera's unsaved work counts). */
const withoutRoi = computed(() => {
  const covered = new Set(doc.value.rois.map((r) => r.table_id))
  for (const [camId, ids] of Object.entries(setup.roiTables))
    if (Number(camId) !== props.camera.id) ids.forEach((id) => covered.add(id))
  return setup.tables.filter((x) => x.is_active && !covered.has(x.id))
})

const PALETTE = [
  '#38BDF8',
  '#34D399',
  '#F472B6',
  '#FBBF24',
  '#A78BFA',
  '#FB7185',
  '#2DD4BF',
  '#F97316',
]
const colorOf = (tableId: number): string => PALETTE[tableId % PALETTE.length]
const AREA_COLOR: Record<AreaType, string> = {
  entrance_line: '#22C55E',
  queue_area: '#A855F7',
  ignore_area: '#94A3B8',
}

/* ------------------------------ tools ------------------------------ */

function setTool(next: Tool): void {
  tool.value = next
  drawing.value = []
  hover.value = null
  if (next !== 'select') {
    sel.value = null
    vertex.value = null
  }
  if (next === 'polygon' && activeTable.value === null) activeTable.value = nextFreeTable()
}

function cancelDrawing(): void {
  drawing.value = []
  hover.value = null
}

function finishPolygon(): void {
  const poly = drawing.value
  if (poly.length < 3) {
    ui.toast(t('setup.step4.problems.too_few'), 'error')
    return
  }
  const problem = polygonProblem(poly)
  if (problem) {
    ui.toast(t(`setup.step4.problems.${problem}`), 'error')
    return
  }
  if (tool.value === 'polygon') {
    if (activeTable.value === null) {
      ui.toast(t('setup.step4.pickTable'), 'error')
      return
    }
    const existing = doc.value.rois.findIndex((r) => r.table_id === activeTable.value)
    const draft = { table_id: activeTable.value, polygon: poly.map((p) => [...p] as Point) }
    if (existing >= 0) doc.value.rois[existing] = draft
    else doc.value.rois.push(draft)
    sel.value = { kind: 'roi', i: existing >= 0 ? existing : doc.value.rois.length - 1 }
    activeTable.value = nextFreeTable()
  } else {
    const type: AreaType = tool.value === 'queue' ? 'queue_area' : 'ignore_area'
    const count = doc.value.areas.filter((a) => a.type === type).length + 1
    doc.value.areas.push({
      type,
      name: `${t(`setup.step4.areaNames.${type}`)} ${count}`,
      geometry: { polygon: poly.map((p) => [...p] as Point) },
    })
    sel.value = { kind: 'area', i: doc.value.areas.length - 1 }
  }
  drawing.value = []
  tool.value = 'select'
  history.commit()
}

function onCanvasDown(e: PointerEvent): void {
  svg.value?.focus({ preventScroll: true })
  const p = toNorm(e)
  if (tool.value === 'select') {
    sel.value = null
    vertex.value = null
    if (view.value.k > 1 || e.button === 1) startPan(e)
    return
  }
  if (e.button !== 0) return
  if (tool.value === 'entrance') {
    drawing.value.push(p)
    if (drawing.value.length === 2) {
      const [p1, p2] = drawing.value
      doc.value.areas.push({
        type: 'entrance_line',
        name: `${t('setup.step4.areaNames.entrance_line')} ${doc.value.areas.filter((a) => a.type === 'entrance_line').length + 1}`,
        geometry: { p1, p2, in_side: 'left' },
      })
      sel.value = { kind: 'area', i: doc.value.areas.length - 1 }
      drawing.value = []
      tool.value = 'select'
      history.commit()
    }
    return
  }
  // polygon-like tools: clicking the first vertex again closes the shape
  const first = drawing.value[0]
  if (
    first &&
    drawing.value.length >= 3 &&
    Math.hypot((first[0] - p[0]) * W, (first[1] - p[1]) * H.value) < 12 * unit.value
  ) {
    finishPolygon()
    return
  }
  drawing.value.push(p)
}

function onCanvasDblClick(e: MouseEvent): void {
  if (tool.value === 'polygon' || tool.value === 'queue' || tool.value === 'ignore') {
    // the two clicks of a double click each added a vertex at the same spot: drop the duplicate
    const n = drawing.value.length
    if (n >= 2 && samePoint(drawing.value[n - 1], drawing.value[n - 2])) drawing.value.pop()
    else if (n >= 1) drawing.value.pop()
    finishPolygon()
    return
  }
  void e
}
const samePoint = (a: Point, b: Point): boolean =>
  Math.hypot((a[0] - b[0]) * W, (a[1] - b[1]) * H.value) < 3 * unit.value

function onMove(e: PointerEvent): void {
  if (pan) {
    const dx = ((e.clientX - pan.sx) * (W / view.value.k)) / (svgWidth.value || 1)
    const dy = ((e.clientY - pan.sy) * (W / view.value.k)) / (svgWidth.value || 1)
    view.value.x = pan.vx - dx
    view.value.y = pan.vy - dy
    clampView()
    return
  }
  if (drawing.value.length) hover.value = toNorm(e)
  if (drag) {
    const p = toNorm(e)
    const target =
      drag.kind === 'roi'
        ? doc.value.rois[drag.i]?.polygon
        : drag.kind === 'poly'
          ? areaPolygon(doc.value.areas[drag.i])
          : null
    if (target) target[drag.v] = p
    else if (drag.kind === 'line') {
      const g = doc.value.areas[drag.i]?.geometry as { p1: Point; p2: Point } | undefined
      if (g && drag.v === 0) g.p1 = p
      else if (g) g.p2 = p
    }
  }
}

let pan: { sx: number; sy: number; vx: number; vy: number } | null = null
function startPan(e: PointerEvent): void {
  pan = { sx: e.clientX, sy: e.clientY, vx: view.value.x, vy: view.value.y }
  svg.value?.setPointerCapture(e.pointerId)
}

let drag: { kind: 'roi' | 'poly' | 'line'; i: number; v: number } | null = null
function startDrag(e: PointerEvent, kind: 'roi' | 'poly' | 'line', i: number, v: number): void {
  if (tool.value !== 'select') return
  e.stopPropagation()
  sel.value = { kind: kind === 'roi' ? 'roi' : 'area', i }
  vertex.value = v
  drag = { kind, i, v }
  svg.value?.setPointerCapture(e.pointerId)
}
function onUp(): void {
  if (drag) history.commit()
  drag = null
  pan = null
}

function selectShape(kind: 'roi' | 'area', i: number, e?: Event): void {
  if (tool.value !== 'select') return
  e?.stopPropagation()
  sel.value = { kind, i }
  vertex.value = null
}

/** Double click on an edge of the selected polygon inserts a vertex there. */
function insertVertex(e: MouseEvent, kind: 'roi' | 'area', i: number): void {
  if (tool.value !== 'select') return
  e.stopPropagation()
  const poly = kind === 'roi' ? doc.value.rois[i].polygon : areaPolygon(doc.value.areas[i])
  if (!poly) return
  const p = toNorm(e)
  let best = 0
  let bestD = Infinity
  poly.forEach((a, idx) => {
    const b = poly[(idx + 1) % poly.length]
    const dx = b[0] - a[0]
    const dy = b[1] - a[1]
    const len2 = dx * dx + dy * dy || 1
    const tt = clamp(((p[0] - a[0]) * dx + (p[1] - a[1]) * dy) / len2, 0, 1)
    const d = Math.hypot(a[0] + tt * dx - p[0], a[1] + tt * dy - p[1])
    if (d < bestD) {
      bestD = d
      best = idx
    }
  })
  poly.splice(best + 1, 0, p)
  vertex.value = best + 1
  history.commit()
}

function deleteSelection(): void {
  const s = sel.value
  if (!s) return
  const poly = s.kind === 'roi' ? doc.value.rois[s.i]?.polygon : areaPolygon(doc.value.areas[s.i])
  if (vertex.value !== null && poly && poly.length > 3) {
    poly.splice(vertex.value, 1)
    vertex.value = null
  } else {
    if (s.kind === 'roi') doc.value.rois.splice(s.i, 1)
    else doc.value.areas.splice(s.i, 1)
    sel.value = null
    vertex.value = null
  }
  history.commit()
}

function removeRoi(i: number): void {
  doc.value.rois.splice(i, 1)
  sel.value = null
  history.commit()
}
function removeArea(i: number): void {
  doc.value.areas.splice(i, 1)
  sel.value = null
  history.commit()
}
function rebind(i: number, tableId: number | null): void {
  if (tableId === null) return
  const other = doc.value.rois.findIndex((r, j) => j !== i && r.table_id === tableId)
  if (other >= 0) {
    ui.toast(t('setup.step4.alreadyBound', { n: numberOf(tableId) }), 'error')
    return
  }
  doc.value.rois[i].table_id = tableId
  history.commit()
}
function flipSide(i: number): void {
  const g = doc.value.areas[i].geometry as { in_side: 'left' | 'right' }
  g.in_side = g.in_side === 'left' ? 'right' : 'left'
  history.commit()
}

function onKey(e: KeyboardEvent): void {
  const target = e.target as HTMLElement
  if (['INPUT', 'SELECT', 'TEXTAREA'].includes(target.tagName)) return
  const mod = e.ctrlKey || e.metaKey
  if (mod && e.key.toLowerCase() === 'z') {
    e.preventDefault()
    if (e.shiftKey) history.redo()
    else history.undo()
  } else if (mod && e.key.toLowerCase() === 'y') {
    e.preventDefault()
    history.redo()
  } else if (e.key === 'Enter' && drawing.value.length) {
    e.preventDefault()
    finishPolygon()
  } else if (e.key === 'Escape') {
    if (drawing.value.length) cancelDrawing()
    else if (tool.value !== 'select') setTool('select')
    else sel.value = null
  } else if (e.key === 'Backspace' && drawing.value.length) {
    e.preventDefault()
    drawing.value.pop()
  } else if ((e.key === 'Delete' || e.key === 'Backspace') && sel.value) {
    e.preventDefault()
    deleteSelection()
  } else if (e.key === 'v') setTool('select')
  else if (e.key === 'p') setTool('polygon')
}

/* ------------------------------ save ------------------------------ */

async function save(): Promise<void> {
  formError.value = null
  if (hasProblem.value) {
    formError.value = t('setup.step4.fixShapes')
    return
  }
  saving.value = true
  try {
    const rois: Roi[] = doc.value.rois.map((r) => ({ table_id: r.table_id, polygon: r.polygon }))
    const items: CameraArea[] = doc.value.areas.map((a) => ({
      ...(a.id ? { id: a.id } : {}),
      type: a.type,
      name: a.name.trim() || t(`setup.step4.areaNames.${a.type}`),
      geometry: a.geometry,
    }))
    await camerasApi.saveRois(props.camera.id, rois)
    const savedAreas = await camerasApi.saveAreas(props.camera.id, items)
    setup.setRois(props.camera.id, rois)
    // pick up the ids of new areas so a second save updates instead of duplicating
    if (Array.isArray(savedAreas) && savedAreas.length === doc.value.areas.length)
      savedAreas.forEach((a, i) => (doc.value.areas[i].id = a.id))
    saved.value = JSON.parse(JSON.stringify(doc.value))
    history.reset()
    ui.toast(t('setup.step4.saved'), 'success')
    emit('saved')
  } catch (e) {
    const err = toApiError(e)
    const fields = Object.values(fieldErrors(err))
    if (err.status !== 402) formError.value = fields[0] ?? err.message ?? t('errors.server_error')
  } finally {
    saving.value = false
  }
}

const TOOLS = computed(() => [
  { id: 'select' as Tool, icon: 'hand', label: t('setup.step4.tools.select'), key: 'V' },
  { id: 'polygon' as Tool, icon: 'polygon', label: t('setup.step4.tools.polygon'), key: 'P' },
  { id: 'entrance' as Tool, icon: 'line', label: t('setup.step4.tools.entrance'), key: '' },
  { id: 'queue' as Tool, icon: 'users', label: t('setup.step4.tools.queue'), key: '' },
  { id: 'ignore' as Tool, icon: 'x', label: t('setup.step4.tools.ignore'), key: '' },
])
const hintKey = computed(() =>
  tool.value === 'select'
    ? 'setup.step4.hints.select'
    : tool.value === 'entrance'
      ? 'setup.step4.hints.entrance'
      : 'setup.step4.hints.polygon',
)
function lineArrow(g: { p1: Point; p2: Point; in_side: 'left' | 'right' }) {
  const mid: Point = [(g.p1[0] + g.p2[0]) / 2, (g.p1[1] + g.p2[1]) / 2]
  const n = sideNormal(g.p1, g.p2, g.in_side)
  const len = 0.07
  const [mx, my] = px(mid)
  return { x1: mx, y1: my, x2: mx + n[0] * len * W, y2: my + n[1] * len * W }
}
const vr = (n: number): number => n * unit.value
</script>

<template>
  <div class="grid gap-5 xl:grid-cols-[minmax(0,1fr)_320px]" @keydown="onKey">
    <section class="flex min-w-0 flex-col gap-3">
      <div
        class="flex flex-wrap items-center gap-2"
        role="toolbar"
        :aria-label="t('setup.step4.toolbar')"
      >
        <Button
          v-for="tl in TOOLS"
          :key="tl.id"
          size="sm"
          :variant="tool === tl.id ? 'primary' : 'secondary'"
          :icon="tl.icon"
          :aria-pressed="tool === tl.id"
          :title="tl.key ? `${tl.label} (${tl.key})` : tl.label"
          :data-testid="`roi-tool-${tl.id}`"
          @click="setTool(tl.id)"
        >
          {{ tl.label }}
        </Button>
        <span class="mx-1 h-5 w-px bg-[var(--line)]" />
        <Button
          variant="ghost"
          size="sm"
          icon="undo"
          :disabled="!history.canUndo.value"
          :aria-label="t('setup.step3.undo')"
          @click="history.undo()"
        />
        <Button
          variant="ghost"
          size="sm"
          icon="redo"
          :disabled="!history.canRedo.value"
          :aria-label="t('setup.step3.redo')"
          @click="history.redo()"
        />
        <Button
          variant="ghost"
          size="sm"
          icon="zoomOut"
          :aria-label="t('setup.step4.zoomOut')"
          @click="zoomBy(1 / 1.3)"
        />
        <Button
          variant="ghost"
          size="sm"
          icon="zoomIn"
          :aria-label="t('setup.step4.zoomIn')"
          @click="zoomBy(1.3)"
        />
        <Select
          v-if="tool === 'polygon'"
          v-model="activeTable"
          :options="tableOptions"
          size="sm"
          :label="undefined"
          class="min-w-36"
          testid="roi-table"
          :aria-label="t('setup.step4.forTable')"
        />
        <Button
          class="ml-auto"
          variant="primary"
          icon="check"
          :loading="saving"
          :disabled="!dirty || hasProblem"
          data-testid="roi-save"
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
      <p
        v-else-if="firstProblem"
        role="alert"
        data-testid="roi-problem"
        class="flex items-center gap-2 rounded-lg bg-red-500/10 px-3 py-2 text-body text-red-700 dark:text-red-300"
      >
        <Icon name="alert" :size="16" />
        {{ t(`setup.step4.problems.${firstProblem}`) }}
      </p>

      <div
        class="relative overflow-hidden rounded-[var(--radius-panel)] border border-[var(--line)] bg-[#0B1220]"
      >
        <svg
          ref="svg"
          :viewBox="viewBox"
          tabindex="0"
          class="block w-full touch-none outline-offset-[-2px] select-none"
          :class="
            tool === 'select' ? (view.k > 1 ? 'cursor-grab' : 'cursor-default') : 'cursor-crosshair'
          "
          :style="{ aspectRatio: String(aspect) }"
          role="application"
          :aria-label="t('setup.step4.canvas')"
          data-testid="roi-canvas"
          @pointerdown="onCanvasDown"
          @pointermove="onMove"
          @pointerup="onUp"
          @pointercancel="onUp"
          @dblclick="onCanvasDblClick"
          @wheel="onWheel"
        >
          <rect :width="W" :height="H" fill="#0B1220" />
          <image
            v-if="snap.url.value"
            :href="snap.url.value"
            :width="W"
            :height="H"
            preserveAspectRatio="none"
          />
          <text
            v-else
            :x="W / 2"
            :y="H / 2"
            text-anchor="middle"
            fill="#8592ab"
            :font-size="vr(14)"
          >
            {{ t('setup.step2.noSnapshot') }}
          </text>

          <!-- areas -->
          <g v-for="(a, i) in doc.areas" :key="`a${i}`">
            <template v-if="'polygon' in a.geometry">
              <polygon
                :points="pts(a.geometry.polygon)"
                :fill="AREA_COLOR[a.type]"
                :fill-opacity="
                  sel?.kind === 'area' && sel.i === i ? 0.32 : a.type === 'ignore_area' ? 0.35 : 0.2
                "
                :stroke="areaProblems[i] ? '#EF4444' : AREA_COLOR[a.type]"
                :stroke-dasharray="a.type === 'ignore_area' ? '8 5' : undefined"
                stroke-width="2.5"
                vector-effect="non-scaling-stroke"
                :data-testid="`area-${a.type}`"
                @pointerdown="selectShape('area', i, $event)"
                @dblclick="insertVertex($event, 'area', i)"
              />
              <text
                :x="px(centroid(a.geometry.polygon))[0]"
                :y="px(centroid(a.geometry.polygon))[1]"
                text-anchor="middle"
                fill="#fff"
                :font-size="vr(13)"
                font-weight="600"
                paint-order="stroke"
                stroke="#0B1220"
                :stroke-width="vr(3)"
                pointer-events="none"
              >
                {{ a.name }}
              </text>
            </template>
            <template v-else>
              <line
                :x1="px(a.geometry.p1)[0]"
                :y1="px(a.geometry.p1)[1]"
                :x2="px(a.geometry.p2)[0]"
                :y2="px(a.geometry.p2)[1]"
                :stroke="AREA_COLOR.entrance_line"
                :stroke-width="vr(sel?.kind === 'area' && sel.i === i ? 5 : 3.5)"
                stroke-linecap="round"
                data-testid="area-entrance_line"
                @pointerdown="selectShape('area', i, $event)"
              />
              <line
                v-bind="lineArrow(a.geometry)"
                :stroke="AREA_COLOR.entrance_line"
                :stroke-width="vr(3)"
                marker-end="url(#roi-arrow)"
                pointer-events="none"
              />
              <text
                :x="lineArrow(a.geometry).x2"
                :y="lineArrow(a.geometry).y2 + vr(14)"
                text-anchor="middle"
                fill="#fff"
                :font-size="vr(12)"
                font-weight="700"
                paint-order="stroke"
                stroke="#0B1220"
                :stroke-width="vr(3)"
                pointer-events="none"
              >
                {{ t('setup.step4.in') }}
              </text>
            </template>
          </g>

          <defs>
            <marker
              id="roi-arrow"
              viewBox="0 0 10 10"
              refX="8"
              refY="5"
              markerWidth="5"
              markerHeight="5"
              orient="auto-start-reverse"
            >
              <path d="M0 0L10 5L0 10z" fill="#22C55E" />
            </marker>
          </defs>

          <!-- table ROIs -->
          <g v-for="(r, i) in doc.rois" :key="`r${r.table_id}`">
            <polygon
              :points="pts(r.polygon)"
              :fill="colorOf(r.table_id)"
              :fill-opacity="sel?.kind === 'roi' && sel.i === i ? 0.34 : 0.2"
              :stroke="
                roiProblems[i]
                  ? '#EF4444'
                  : sel?.kind === 'roi' && sel.i === i
                    ? '#F59E0B'
                    : colorOf(r.table_id)
              "
              :stroke-width="roiProblems[i] || (sel?.kind === 'roi' && sel.i === i) ? 3 : 2"
              vector-effect="non-scaling-stroke"
              class="cursor-pointer"
              :data-testid="`roi-poly-${numberOf(r.table_id)}`"
              @pointerdown="selectShape('roi', i, $event)"
              @dblclick="insertVertex($event, 'roi', i)"
            />
            <text
              :x="px(centroid(r.polygon))[0]"
              :y="px(centroid(r.polygon))[1] + vr(5)"
              text-anchor="middle"
              fill="#fff"
              :font-size="vr(16)"
              font-weight="700"
              paint-order="stroke"
              stroke="#0B1220"
              :stroke-width="vr(3.5)"
              pointer-events="none"
            >
              {{ numberOf(r.table_id) }}
            </text>
          </g>

          <!-- handles of the selection -->
          <template v-if="sel && tool === 'select'">
            <template v-if="sel.kind === 'roi' && doc.rois[sel.i]">
              <circle
                v-for="(p, vi) in doc.rois[sel.i].polygon"
                :key="`rv${vi}`"
                :cx="px(p)[0]"
                :cy="px(p)[1]"
                :r="vr(vertex === vi ? 7 : 5.5)"
                :fill="vertex === vi ? '#F59E0B' : '#fff'"
                stroke="#0B1220"
                :stroke-width="vr(1.5)"
                class="cursor-move"
                data-testid="roi-vertex"
                @pointerdown="startDrag($event, 'roi', sel.i, vi)"
              />
            </template>
            <template v-else-if="sel.kind === 'area' && doc.areas[sel.i]">
              <template v-if="'polygon' in doc.areas[sel.i].geometry">
                <circle
                  v-for="(p, vi) in areaPolygon(doc.areas[sel.i]) ?? []"
                  :key="`av${vi}`"
                  :cx="px(p)[0]"
                  :cy="px(p)[1]"
                  :r="vr(vertex === vi ? 7 : 5.5)"
                  :fill="vertex === vi ? '#F59E0B' : '#fff'"
                  stroke="#0B1220"
                  :stroke-width="vr(1.5)"
                  class="cursor-move"
                  @pointerdown="startDrag($event, 'poly', sel.i, vi)"
                />
              </template>
              <template v-else>
                <circle
                  v-for="(p, vi) in [
                    (doc.areas[sel.i].geometry as { p1: Point }).p1,
                    (doc.areas[sel.i].geometry as { p2: Point }).p2,
                  ]"
                  :key="`lv${vi}`"
                  :cx="px(p)[0]"
                  :cy="px(p)[1]"
                  :r="vr(6.5)"
                  fill="#fff"
                  stroke="#0B1220"
                  :stroke-width="vr(1.5)"
                  class="cursor-move"
                  @pointerdown="startDrag($event, 'line', sel.i, vi)"
                />
              </template>
            </template>
          </template>

          <!-- polygon being drawn -->
          <g v-if="drawing.length" pointer-events="none">
            <polyline
              :points="pts(hover ? [...drawing, hover] : drawing)"
              fill="none"
              :stroke="drawing.length >= 3 && polygonProblem(drawing) ? '#EF4444' : '#F59E0B'"
              stroke-width="2.5"
              stroke-dasharray="6 4"
              vector-effect="non-scaling-stroke"
            />
            <circle
              v-for="(p, i) in drawing"
              :key="i"
              :cx="px(p)[0]"
              :cy="px(p)[1]"
              :r="vr(i === 0 && drawing.length >= 3 ? 8 : 5)"
              :fill="i === 0 ? '#F59E0B' : '#fff'"
              stroke="#0B1220"
              :stroke-width="vr(1.5)"
            />
          </g>
        </svg>
        <p
          class="pointer-events-none absolute bottom-2 left-3 rounded bg-[#0B1220]/75 px-2 py-1 text-small text-[#E6EBF5]"
        >
          {{ t(hintKey) }}
        </p>
      </div>

      <div class="flex flex-wrap items-center gap-3 text-body">
        <Badge :tone="withoutRoi.length ? 'warning' : 'success'" data-testid="roi-missing">
          {{ t('setup.step4.withoutRoi', { n: withoutRoi.length }) }}
        </Badge>
        <span v-if="withoutRoi.length" class="text-small text-[var(--muted)]">
          {{ withoutRoi.map((x) => x.number).join(', ') }}
        </span>
        <Button
          v-if="!snap.url.value"
          size="sm"
          icon="refresh"
          :loading="snap.state.value === 'waiting'"
          @click="snap.request()"
        >
          {{ t('setup.step2.snapshot') }}
        </Button>
      </div>
    </section>

    <aside class="flex flex-col gap-4">
      <section class="hv-surface p-4" :aria-label="t('setup.step4.rois')">
        <h3 class="font-semibold">{{ t('setup.step4.rois') }}</h3>
        <p v-if="loading" class="mt-2 text-small text-[var(--muted)]">{{ t('common.loading') }}</p>
        <p v-else-if="!doc.rois.length" class="mt-2 text-body text-[var(--muted)]">
          {{ t('setup.step4.noRois') }}
        </p>
        <ul class="mt-2 flex flex-col gap-1.5">
          <li
            v-for="(r, i) in doc.rois"
            :key="r.table_id"
            class="flex items-center gap-2 rounded-lg px-2 py-1.5"
            :class="sel?.kind === 'roi' && sel.i === i ? 'bg-[var(--surface-2)]' : ''"
          >
            <span class="size-3 rounded-sm" :style="{ background: colorOf(r.table_id) }" />
            <button
              type="button"
              class="flex-1 text-left font-medium"
              @click="selectShape('roi', i)"
            >
              {{ numberOf(r.table_id) }}
            </button>
            <Icon
              v-if="roiProblems[i]"
              name="alert"
              :size="16"
              class="text-red-500"
              :title="t(`setup.step4.problems.${roiProblems[i]}`)"
            />
            <Select
              :model-value="r.table_id"
              :options="tableOptions.map((o) => ({ ...o, value: o.value as number }))"
              size="sm"
              class="w-28"
              :aria-label="t('setup.step4.forTable')"
              @update:model-value="rebind(i, $event as number)"
            />
            <button
              type="button"
              class="rounded p-1 text-[var(--muted)] hover:text-red-600"
              :aria-label="t('common.delete')"
              @click="removeRoi(i)"
            >
              <Icon name="x" :size="16" />
            </button>
          </li>
        </ul>
      </section>

      <section class="hv-surface p-4" :aria-label="t('setup.step4.areas')">
        <h3 class="font-semibold">{{ t('setup.step4.areas') }}</h3>
        <p v-if="!doc.areas.length" class="mt-2 text-body text-[var(--muted)]">
          {{ t('setup.step4.noAreas') }}
        </p>
        <ul class="mt-2 flex flex-col gap-2">
          <li
            v-for="(a, i) in doc.areas"
            :key="i"
            class="flex flex-col gap-2 rounded-lg border border-[var(--line)] p-2.5"
            :class="sel?.kind === 'area' && sel.i === i ? 'border-brand' : ''"
          >
            <div class="flex items-center gap-2">
              <span class="size-3 rounded-sm" :style="{ background: AREA_COLOR[a.type] }" />
              <Input
                v-model="a.name"
                class="flex-1"
                :aria-label="t('setup.step3.number')"
                @change="history.commit()"
              />
              <button
                type="button"
                class="rounded p-1 text-[var(--muted)] hover:text-red-600"
                :aria-label="t('common.delete')"
                @click="removeArea(i)"
              >
                <Icon name="x" :size="16" />
              </button>
            </div>
            <div class="flex items-center justify-between text-small text-[var(--muted)]">
              <span>{{ t(`setup.step4.areaNames.${a.type}`) }}</span>
              <Button
                v-if="'p1' in a.geometry"
                size="sm"
                variant="secondary"
                icon="refresh"
                data-testid="area-flip-side"
                @click="flipSide(i)"
              >
                {{
                  t('setup.step4.inSide', { side: t(`setup.step4.sides.${a.geometry.in_side}`) })
                }}
              </Button>
            </div>
          </li>
        </ul>
      </section>
    </aside>
  </div>
</template>
