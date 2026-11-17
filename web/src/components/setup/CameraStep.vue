<script setup lang="ts">
import { computed, onBeforeUnmount, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { z } from 'zod'
import { toApiError } from '@/api/errors'
import type { Camera } from '@/api/types'
import { camerasApi } from '@/api/venues'
import CameraSnapshot from '@/components/setup/CameraSnapshot.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Input from '@/components/ui/Input.vue'
import Select from '@/components/ui/Select.vue'
import { useForm } from '@/composables/useForm'
import { rules } from '@/lib/validation'
import { useSetupStore } from '@/stores/setup'
import { useUiStore } from '@/stores/ui'

/** Step 2: cameras. Add (RTSP or file), check the stream, take a snapshot (05 §3.6). */
const props = defineProps<{ venueId: number }>()
const { t } = useI18n()
const setup = useSetupStore()
const ui = useUiStore()

type TestState = {
  phase: 'idle' | 'running' | 'online' | 'offline' | 'timeout'
  resolution?: string
}
const tests = reactive<Record<number, TestState>>({})
const open = ref<number | null>(null)
const toDelete = ref<Camera | null>(null)
const showHelp = ref(false)
const revealUrl = ref(false)
let alive = true
onBeforeUnmount(() => (alive = false))

const schema = z
  .object({
    name: rules.length(1, 120),
    edge_device_id: z.coerce
      .number()
      .int()
      .min(1, JSON.stringify({ key: 'validation.required' })),
    source_type: z.enum(['rtsp', 'file']),
    rtsp_url: z.string().trim(),
    file_path: z.string().trim(),
    fps_target: rules.intRange(1, 10),
  })
  .superRefine((v, ctx) => {
    if (v.source_type === 'rtsp' && !/^rtsps?:\/\/\S+$/i.test(v.rtsp_url))
      ctx.addIssue({
        code: 'custom',
        path: ['rtsp_url'],
        message: JSON.stringify({ key: 'validation.rtsp' }),
      })
    if (v.source_type === 'file' && !v.file_path)
      ctx.addIssue({
        code: 'custom',
        path: ['file_path'],
        message: JSON.stringify({ key: 'validation.required' }),
      })
  })

const form = useForm(
  {
    name: '',
    edge_device_id: setup.devices[0]?.id ?? 0,
    source_type: 'rtsp' as 'rtsp' | 'file',
    rtsp_url: '',
    file_path: '',
    fps_target: 3,
  },
  schema,
)

const deviceOptions = computed(() => setup.devices.map((d) => ({ value: d.id, label: d.name })))
const RTSP_HINTS = [
  'Hikvision: rtsp://user:pass@IP:554/Streaming/Channels/101',
  'Dahua: rtsp://user:pass@IP:554/cam/realmonitor?channel=1&subtype=0',
  'TP-Link Tapo: rtsp://user:pass@IP:554/stream1',
  'ONVIF: rtsp://user:pass@IP:554/onvif1',
]
const RTSP_EXAMPLE = 'rtsp://user:password@192.168.1.20:554/stream1'
const isRtsp = computed(() => form.values.source_type === 'rtsp')
const sourceOptions = computed(() => [
  { value: 'rtsp', label: 'RTSP' },
  { value: 'file', label: t('setup.step2.sourceFile') },
])

async function add(): Promise<void> {
  if (!form.values.edge_device_id && setup.devices.length)
    form.values.edge_device_id = setup.devices[0].id
  await form.submit(async (v) => {
    const camera = await camerasApi.create(props.venueId, {
      name: String(v.name).trim(),
      edge_device_id: Number(v.edge_device_id),
      source_type: v.source_type,
      rtsp_url: v.source_type === 'rtsp' ? String(v.rtsp_url).trim() : null,
      file_path: v.source_type === 'file' ? String(v.file_path).trim() : null,
      fps_target: Number(v.fps_target),
    })
    await setup.refreshCameras()
    form.values.name = ''
    form.values.rtsp_url = ''
    form.values.file_path = ''
    open.value = camera.id
    ui.toast(t('setup.step2.added'), 'success')
  })
}

function resolutionOf(c: Camera): string | undefined {
  return c.resolution?.w && c.resolution?.h ? `${c.resolution.w}×${c.resolution.h}` : undefined
}

/** `POST test` → wait for the agent's answer (up to 30 s): the camera row flips to online/offline. */
async function runTest(camera: Camera): Promise<void> {
  const before = { status: camera.status, frame: camera.last_frame_at }
  tests[camera.id] = { phase: 'running' }
  try {
    await camerasApi.test(camera.id)
    const deadline = Date.now() + 30_000
    while (alive && Date.now() < deadline) {
      await new Promise((r) => setTimeout(r, 2000))
      if (!alive) return
      const fresh = await camerasApi.show(camera.id)
      const answered =
        (fresh.status !== 'unknown' && fresh.status !== before.status) ||
        (fresh.last_frame_at !== null && fresh.last_frame_at !== before.frame) ||
        fresh.status === 'offline'
      if (answered) {
        tests[camera.id] = {
          phase: fresh.status === 'online' || fresh.status === 'degraded' ? 'online' : 'offline',
          resolution: resolutionOf(fresh),
        }
        await setup.refreshCameras()
        open.value = camera.id
        return
      }
    }
    tests[camera.id] = { phase: 'timeout' }
  } catch (e) {
    tests[camera.id] = { phase: 'offline' }
    ui.toast(toApiError(e).message || t('errors.server_error'), 'error')
  }
}

async function remove(): Promise<void> {
  const c = toDelete.value
  if (!c) return
  try {
    await camerasApi.remove(c.id)
    await setup.refreshCameras()
    toDelete.value = null
    ui.toast(t('common.deleted'), 'success')
  } catch (e) {
    ui.toast(toApiError(e).message || t('errors.server_error'), 'error')
  }
}

function statusTone(s: Camera['status']): 'success' | 'danger' | 'warning' | 'neutral' {
  return s === 'online'
    ? 'success'
    : s === 'offline'
      ? 'danger'
      : s === 'degraded'
        ? 'warning'
        : 'neutral'
}
</script>

<template>
  <div class="grid gap-6 xl:grid-cols-[minmax(0,1fr)_360px]">
    <section class="flex min-w-0 flex-col gap-4" :aria-label="t('setup.step2.title')">
      <EmptyState
        v-if="!setup.cameras.length"
        :title="t('setup.step2.emptyTitle')"
        :text="t('setup.step2.emptyText')"
        icon="video"
      />

      <article
        v-for="c in setup.cameras"
        :key="c.id"
        class="hv-surface overflow-hidden"
        :data-testid="`camera-card-${c.id}`"
      >
        <header class="flex flex-wrap items-center gap-3 px-5 py-4">
          <div class="min-w-0 flex-1">
            <h3 class="truncate font-semibold">{{ c.name }}</h3>
            <p class="truncate text-small text-[var(--muted)]">
              {{ c.source_type === 'rtsp' ? (c.rtsp_url_masked ?? 'RTSP') : c.file_path }}
              <span v-if="resolutionOf(c)"> · {{ resolutionOf(c) }}</span>
              · {{ t('setup.step2.fpsShort', { n: c.fps_target }) }}
            </p>
          </div>
          <Badge :tone="statusTone(c.status)" data-testid="camera-status">
            {{ t(`setup.step2.status.${c.status}`) }}
          </Badge>
          <Button
            size="sm"
            icon="play"
            :loading="tests[c.id]?.phase === 'running'"
            data-testid="setup-camera-test"
            @click="runTest(c)"
          >
            {{ t('setup.step2.test') }}
          </Button>
          <Button
            size="sm"
            variant="ghost"
            icon="eye"
            :aria-expanded="open === c.id"
            data-testid="camera-open"
            @click="open = open === c.id ? null : c.id"
          >
            {{ t('setup.step2.snapshot') }}
          </Button>
          <Button
            size="sm"
            variant="ghost"
            icon="trash"
            :aria-label="t('common.delete')"
            @click="toDelete = c"
          />
        </header>

        <p
          v-if="tests[c.id] && tests[c.id].phase !== 'idle'"
          class="border-t border-[var(--line)] px-5 py-3 text-body"
          :class="{
            'text-green-700 dark:text-green-400': tests[c.id].phase === 'online',
            'text-red-700 dark:text-red-400': tests[c.id].phase === 'offline',
            'text-amber-700 dark:text-amber-300': tests[c.id].phase === 'timeout',
            'text-[var(--muted)]': tests[c.id].phase === 'running',
          }"
          role="status"
          data-testid="camera-test-result"
        >
          <template v-if="tests[c.id].phase === 'running'">{{
            t('setup.step2.testRunning')
          }}</template>
          <template v-else-if="tests[c.id].phase === 'online'">
            {{ t('setup.step2.testOnline', { resolution: tests[c.id].resolution ?? '—' }) }}
          </template>
          <template v-else-if="tests[c.id].phase === 'offline'">{{
            t('setup.step2.testOffline')
          }}</template>
          <template v-else>{{ t('setup.step2.testTimeout') }}</template>
        </p>

        <div v-if="open === c.id" class="border-t border-[var(--line)] p-5">
          <CameraSnapshot :camera-id="c.id" />
        </div>
      </article>
    </section>

    <aside class="hv-surface h-fit p-5">
      <h3 class="font-semibold">{{ t('setup.step2.addTitle') }}</h3>
      <p
        v-if="!setup.devices.length"
        class="mt-3 rounded-lg bg-brand/10 px-3 py-2 text-body text-amber-800 dark:text-amber-300"
      >
        {{ t('setup.step2.needDevice') }}
      </p>
      <form class="mt-4 flex flex-col gap-3.5" novalidate @submit.prevent="add">
        <Input
          v-model="form.values.name"
          :label="t('setup.step2.name')"
          :error="form.errors.name"
          testid="camera-name"
        />
        <Select
          v-model="form.values.edge_device_id"
          :label="t('setup.step2.device')"
          :options="deviceOptions"
          :error="form.errors.edge_device_id"
          testid="camera-device"
        />
        <Select
          v-model="form.values.source_type"
          :label="t('setup.step2.source')"
          :options="sourceOptions"
          testid="camera-source"
        />
        <div v-if="isRtsp" class="flex flex-col gap-3.5">
          <Input
            v-model="form.values.rtsp_url"
            :label="t('setup.step2.rtsp')"
            :type="revealUrl ? 'text' : 'password'"
            :placeholder="RTSP_EXAMPLE"
            autocomplete="off"
            :error="form.errors.rtsp_url"
            testid="camera-rtsp"
          >
            <template #suffix>
              <button
                type="button"
                class="absolute top-1/2 right-2 -translate-y-1/2 rounded p-1.5 text-[var(--muted)] hover:text-[var(--ink)]"
                :aria-label="revealUrl ? t('setup.step2.hideUrl') : t('setup.step2.showUrl')"
                :aria-pressed="revealUrl"
                @click="revealUrl = !revealUrl"
              >
                <svg
                  viewBox="0 0 24 24"
                  class="size-4"
                  fill="none"
                  stroke="currentColor"
                  stroke-width="2"
                  aria-hidden="true"
                >
                  <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z" />
                  <circle cx="12" cy="12" r="3" />
                </svg>
              </button>
            </template>
          </Input>
          <button
            type="button"
            class="-mt-1 self-start text-small text-azure underline-offset-4 hover:underline"
            @click="showHelp = !showHelp"
          >
            {{ t('setup.step2.rtspHelp') }}
          </button>
          <ul
            v-if="showHelp"
            class="rounded-lg bg-[var(--surface-2)] p-3 font-mono text-[12px] leading-5 break-all text-[var(--ink-2)]"
          >
            <li v-for="h in RTSP_HINTS" :key="h">{{ h }}</li>
          </ul>
        </div>
        <Input
          v-if="!isRtsp"
          v-model="form.values.file_path"
          :label="t('setup.step2.filePath')"
          placeholder="/data/videos/hall.mp4"
          :error="form.errors.file_path"
          testid="camera-file"
        />
        <Input
          v-model="form.values.fps_target"
          :label="t('setup.step2.fps')"
          type="number"
          :min="1"
          :max="10"
          :error="form.errors.fps_target"
          testid="camera-fps"
        />
        <p
          v-if="form.formError.value"
          role="alert"
          class="rounded-lg bg-red-500/10 px-3 py-2 text-body text-red-700 dark:text-red-300"
        >
          {{ form.formError.value }}
        </p>
        <Button
          type="submit"
          variant="primary"
          icon="plus"
          :loading="form.pending.value"
          :disabled="!setup.devices.length"
          data-testid="camera-submit"
        >
          {{ t('setup.step2.add') }}
        </Button>
      </form>
    </aside>

    <ConfirmDialog
      :open="toDelete !== null"
      :title="t('setup.step2.deleteTitle')"
      :text="t('setup.step2.deleteText', { name: toDelete?.name ?? '' })"
      :confirm-label="t('common.delete')"
      danger
      @cancel="toDelete = null"
      @confirm="remove"
    />
  </div>
</template>
