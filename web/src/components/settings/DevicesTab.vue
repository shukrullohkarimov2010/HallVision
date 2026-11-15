<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { toApiError } from '@/api/errors'
import type { Camera, EdgeDevice } from '@/api/types'
import { camerasApi, devicesApi } from '@/api/venues'
import CameraSnapshot from '@/components/setup/CameraSnapshot.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Icon from '@/components/ui/Icon.vue'
import Modal from '@/components/ui/Modal.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { useVenueTime } from '@/composables/useVenueTime'
import { useUiStore } from '@/stores/ui'

const props = defineProps<{ venueId: number }>()
const { t } = useI18n()
const ui = useUiStore()
const { dateTime } = useVenueTime()

const devices = ref<EdgeDevice[]>([])
const cameras = ref<Camera[]>([])
const loading = ref(true)
const failed = ref(false)
const snapshotFor = ref<Camera | null>(null)
const removing = ref<{ kind: 'camera' | 'device'; id: number; name: string } | null>(null)
const removeBusy = ref(false)
const testing = ref<number | null>(null)

const byDevice = computed(() => {
  const map = new Map<number, Camera[]>()
  for (const c of cameras.value)
    map.set(c.edge_device_id, [...(map.get(c.edge_device_id) ?? []), c])
  return map
})

async function load(): Promise<void> {
  loading.value = true
  failed.value = false
  try {
    ;[devices.value, cameras.value] = await Promise.all([
      devicesApi.list(props.venueId),
      camerasApi.list(props.venueId),
    ])
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)

const deviceTone = (s: EdgeDevice['status']) =>
  s === 'online' ? 'success' : s === 'offline' ? 'danger' : s === 'pending' ? 'warning' : 'neutral'
const cameraTone = (s: Camera['status']) =>
  s === 'online' ? 'success' : s === 'offline' ? 'danger' : s === 'degraded' ? 'warning' : 'neutral'

/** `POST /cameras/{id}/test` queues the agent command; the result lands in the camera status. */
async function test(c: Camera): Promise<void> {
  testing.value = c.id
  try {
    await camerasApi.test(c.id)
    ui.toast(t('settings.devices.testQueued'), 'info')
    // the agent answers within ~30 s; refresh once shortly after
    setTimeout(async () => {
      try {
        const fresh = await camerasApi.show(c.id)
        cameras.value = cameras.value.map((x) => (x.id === c.id ? fresh : x))
      } catch {
        /* the next page load shows the final state */
      }
    }, 4000)
  } catch (e) {
    ui.toast(toApiError(e).message || t('errors.server_error'), 'error')
  } finally {
    testing.value = null
  }
}

async function remove(): Promise<void> {
  const target = removing.value
  if (!target) return
  removeBusy.value = true
  try {
    if (target.kind === 'camera') {
      await camerasApi.remove(target.id)
      cameras.value = cameras.value.filter((c) => c.id !== target.id)
    } else {
      await devicesApi.remove(target.id)
      devices.value = devices.value.filter((d) => d.id !== target.id)
      cameras.value = cameras.value.filter((c) => c.edge_device_id !== target.id)
    }
    ui.toast(t('common.deleted'), 'success')
    removing.value = null
  } catch (e) {
    ui.toast(toApiError(e).message || t('errors.server_error'), 'error')
  } finally {
    removeBusy.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-4" data-testid="settings-devices">
    <ErrorState v-if="failed" @retry="load" />
    <div v-else-if="loading" class="flex flex-col gap-3">
      <Skeleton v-for="i in 2" :key="i" block height="120px" />
    </div>
    <EmptyState
      v-else-if="!devices.length"
      :title="t('settings.devices.emptyTitle')"
      :text="t('settings.devices.emptyText')"
      icon="cpu"
    >
      <RouterLink
        :to="`/venues/${venueId}/setup`"
        class="inline-flex h-10 items-center rounded-[var(--radius-control)] bg-amber px-4 font-medium text-slate-950 hover:bg-amber-400"
      >
        {{ t('settings.devices.toSetup') }}
      </RouterLink>
    </EmptyState>
    <template v-else>
      <section
        v-for="d in devices"
        :key="d.id"
        class="hv-surface overflow-hidden"
        :data-testid="`settings-device-${d.id}`"
      >
        <header class="flex flex-wrap items-center gap-3 px-4 py-3">
          <span class="grid size-10 place-items-center rounded-xl bg-[var(--surface-2)]">
            <Icon name="cpu" :size="20" class="text-[var(--ink-2)]" />
          </span>
          <div class="min-w-0 flex-1">
            <p class="flex items-center gap-2 font-semibold">
              {{ d.name }}
              <Badge :tone="deviceTone(d.status)">{{
                t(`settings.devices.status.${d.status}`)
              }}</Badge>
              <Badge v-if="d.clock_skew_alert" tone="warning">{{
                t('settings.devices.skew')
              }}</Badge>
            </p>
            <p class="text-small text-[var(--muted)]">
              <template v-if="d.agent_version">{{ `v${d.agent_version}` }} · </template>
              {{ t('settings.devices.heartbeat') }}: {{ dateTime(d.last_heartbeat_at) }}
            </p>
          </div>
          <Button
            variant="ghost"
            size="sm"
            icon="trash"
            :data-testid="`settings-device-${d.id}-remove`"
            @click="removing = { kind: 'device', id: d.id, name: d.name }"
          >
            {{ t('common.delete') }}
          </Button>
        </header>
        <ul class="divide-y divide-[var(--line)] border-t border-[var(--line)]">
          <li
            v-for="c in byDevice.get(d.id) ?? []"
            :key="c.id"
            class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3"
            :data-testid="`settings-camera-${c.id}`"
          >
            <Icon name="video" :size="18" class="text-[var(--muted)]" />
            <div class="min-w-0 flex-1 basis-48">
              <p class="flex items-center gap-2 font-medium">
                {{ c.name }}
                <Badge :tone="cameraTone(c.status)">{{
                  t(`settings.devices.camera.${c.status}`)
                }}</Badge>
              </p>
              <p class="tabular truncate text-small text-[var(--muted)]">
                <template v-if="c.resolution.w"
                  >{{ c.resolution.w }}×{{ c.resolution.h }} ·
                </template>
                {{ c.fps_target }} {{ t('settings.devices.fps') }} ·
                {{ c.rtsp_url_masked ?? c.file_path ?? '' }}
              </p>
            </div>
            <div class="flex flex-wrap gap-1.5">
              <Button
                size="sm"
                :loading="testing === c.id"
                :data-testid="`settings-camera-${c.id}-test`"
                @click="test(c)"
              >
                {{ t('settings.devices.test') }}
              </Button>
              <Button
                size="sm"
                icon="eye"
                :data-testid="`settings-camera-${c.id}-snapshot`"
                @click="snapshotFor = c"
              >
                {{ t('settings.devices.snapshot') }}
              </Button>
              <Button
                size="sm"
                variant="ghost"
                icon="trash"
                :aria-label="t('common.delete')"
                :data-testid="`settings-camera-${c.id}-remove`"
                @click="removing = { kind: 'camera', id: c.id, name: c.name }"
              />
            </div>
          </li>
          <li
            v-if="!(byDevice.get(d.id) ?? []).length"
            class="px-4 py-4 text-small text-[var(--muted)]"
          >
            {{ t('settings.devices.noCameras') }}
          </li>
        </ul>
      </section>
      <p class="text-small text-[var(--muted)]">
        <RouterLink :to="`/venues/${venueId}/setup`" class="underline underline-offset-4">{{
          t('settings.devices.toSetup')
        }}</RouterLink>
      </p>
    </template>

    <Modal
      :open="snapshotFor !== null"
      :title="snapshotFor?.name"
      size="lg"
      testid="settings-snapshot-modal"
      @close="snapshotFor = null"
    >
      <CameraSnapshot v-if="snapshotFor" :camera-id="snapshotFor.id" />
    </Modal>

    <ConfirmDialog
      :open="removing !== null"
      :title="t('settings.devices.removeTitle', { name: removing?.name ?? '' })"
      :text="
        removing?.kind === 'device'
          ? t('settings.devices.removeDeviceText')
          : t('settings.devices.removeCameraText')
      "
      :confirm-label="t('common.delete')"
      :loading="removeBusy"
      danger
      @cancel="removing = null"
      @confirm="remove"
    />
  </div>
</template>
