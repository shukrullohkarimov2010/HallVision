<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import {
  adminApi,
  type AdminDevice,
  type AdminDeviceMetrics,
  type DeviceCommandType,
} from '@/api/admin'
import { toApiError } from '@/api/errors'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Drawer from '@/components/ui/Drawer.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import Select from '@/components/ui/Select.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { formatDateTime } from '@/lib/time'
import { useUiStore } from '@/stores/ui'

/** Super admin: edge devices (05 §3.12): status, version, heartbeat, CPU / temperature / outbox, commands. */
const { t, locale } = useI18n()
const ui = useUiStore()

const items = ref<AdminDevice[]>([])
const loading = ref(true)
const failed = ref(false)
const status = ref('')
const statusOptions = computed(() => [
  { value: '', label: t('admin.allStatuses') },
  ...(['online', 'offline', 'pending', 'disabled'] as const).map((s) => ({
    value: s,
    label: t(`settings.devices.status.${s}`),
  })),
])

async function load(): Promise<void> {
  loading.value = true
  failed.value = false
  try {
    items.value = (await adminApi.devices({ status: status.value || undefined })).data
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)
watch(status, () => void load())

const tone = (s: string) =>
  s === 'online' ? 'success' : s === 'offline' ? 'danger' : s === 'pending' ? 'warning' : 'neutral'
/** UTC to UTC: operators read heartbeats in one zone regardless of the venue (no venue context here). */
const when = (iso: string | null) => formatDateTime(iso, 'UTC', locale.value)

// 05 §8: numbers go through Intl in the user's locale (ru: "41,5")
const numberFmt = computed(
  () =>
    new Intl.NumberFormat(locale.value === 'tg' ? 'tg-TJ' : locale.value, {
      maximumFractionDigits: 1,
    }),
)

function metric(d: { metrics?: Record<string, unknown> }, key: string, unit = ''): string {
  const v = d.metrics?.[key]
  return v === undefined || v === null || v === ''
    ? '—'
    : `${typeof v === 'number' ? numberFmt.value.format(v) : v}${unit}`
}

/* ---- drawer ---- */
const open = ref<AdminDevice | null>(null)
const detail = ref<AdminDeviceMetrics | null>(null)
const detailLoading = ref(false)
const sending = ref<DeviceCommandType | null>(null)

const COMMANDS: { type: DeviceCommandType; icon: string }[] = [
  { type: 'refresh_config', icon: 'refresh' },
  { type: 'upload_logs', icon: 'download' },
  { type: 'restart_camera', icon: 'video' },
  { type: 'reboot', icon: 'cpu' },
]

async function show(d: AdminDevice): Promise<void> {
  open.value = d
  detail.value = null
  detailLoading.value = true
  try {
    detail.value = await adminApi.deviceMetrics(d.id)
  } catch {
    detail.value = null
  } finally {
    detailLoading.value = false
  }
}

async function send(type: DeviceCommandType): Promise<void> {
  if (!open.value || sending.value) return
  sending.value = type
  try {
    await adminApi.command(open.value.id, type)
    ui.toast(t('admin.commandQueued', { type: t(`admin.command.${type}`) }), 'success')
  } catch (e) {
    ui.toast(toApiError(e).message || t('errors.server_error'), 'error')
  } finally {
    sending.value = null
  }
}

const tiles = computed(() => {
  const m = detail.value?.metrics ?? {}
  return [
    { key: 'cpu_pct', unit: '%' },
    { key: 'mem_pct', unit: '%' },
    { key: 'temp_c', unit: ' °C' },
    { key: 'disk_free_gb', unit: ' GB' },
    { key: 'outbox_size', unit: '' },
    { key: 'uptime_sec', unit: ' s' },
  ].map((x) => ({ ...x, value: metric({ metrics: m }, x.key, x.unit) }))
})
</script>

<template>
  <div class="flex flex-col gap-4" data-testid="admin-devices">
    <PageHeader :title="t('admin.devices')" :subtitle="t('admin.devicesSubtitle')">
      <Select
        v-model="status"
        :options="statusOptions"
        size="sm"
        class="w-44"
        :aria-label="t('admin.status')"
        testid="admin-device-status"
      />
    </PageHeader>

    <ErrorState v-if="failed" @retry="load" />
    <div v-else-if="loading && !items.length" class="hv-surface flex flex-col gap-3 p-4">
      <Skeleton v-for="i in 5" :key="i" block height="48px" />
    </div>
    <EmptyState v-else-if="!items.length" :title="t('admin.devicesEmpty')" icon="cpu" />
    <div v-else class="hv-surface overflow-x-auto">
      <table
        class="w-full min-w-[820px] border-collapse text-left"
        data-testid="admin-device-table"
      >
        <thead>
          <tr
            class="border-b border-[var(--line)] bg-[var(--surface-2)]/60 text-small text-[var(--muted)]"
          >
            <th class="px-4 py-2 font-medium">{{ t('admin.cols.device') }}</th>
            <th class="px-3 py-2 font-medium">{{ t('admin.status') }}</th>
            <th class="px-3 py-2 font-medium">{{ t('admin.cols.version') }}</th>
            <th class="px-3 py-2 font-medium">{{ t('admin.cols.heartbeat') }}</th>
            <th class="px-3 py-2 text-right font-medium">{{ t('admin.metric.cpu_pct') }}</th>
            <th class="px-3 py-2 text-right font-medium">{{ t('admin.cols.temp') }}</th>
            <th class="px-3 py-2 text-right font-medium">{{ t('admin.cols.outbox') }}</th>
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="d in items"
            :key="d.id"
            class="cursor-pointer border-b border-[var(--line)] last:border-0 hover:bg-[var(--surface-2)]"
            :data-testid="`admin-device-${d.id}`"
            tabindex="0"
            @click="show(d)"
            @keydown.enter="show(d)"
          >
            <td class="px-4 py-3">
              <p class="font-medium">{{ d.name }}</p>
              <p class="text-small text-[var(--muted)]">
                {{ t('admin.org') }} #{{ d.organization_id }} · {{ t('common.venue') }} #{{
                  d.venue_id
                }}
              </p>
            </td>
            <td class="px-3 py-3">
              <Badge :tone="tone(d.status)">{{ t(`settings.devices.status.${d.status}`) }}</Badge>
            </td>
            <td class="tabular px-3 py-3">{{ d.agent_version ?? '—' }}</td>
            <td class="tabular px-3 py-3 text-[var(--ink-2)]">{{ when(d.last_heartbeat_at) }}</td>
            <td class="tabular px-3 py-3 text-right">{{ metric(d, 'cpu_pct', '%') }}</td>
            <td class="tabular px-3 py-3 text-right">{{ metric(d, 'temp_c', ' °C') }}</td>
            <td class="tabular px-3 py-3 text-right">{{ metric(d, 'outbox_size') }}</td>
          </tr>
        </tbody>
      </table>
    </div>

    <Drawer
      :open="open !== null"
      :title="open?.name"
      testid="admin-device-drawer"
      @close="open = null"
    >
      <div v-if="detailLoading" class="flex flex-col gap-3">
        <Skeleton v-for="i in 4" :key="i" block height="56px" />
      </div>
      <div v-else-if="detail" class="flex flex-col gap-5">
        <dl class="grid grid-cols-2 gap-x-4 gap-y-1 text-body">
          <dt class="text-[var(--muted)]">{{ t('admin.cols.version') }}</dt>
          <dd class="tabular">
            {{ detail.agent_version ?? '—' }} / {{ detail.model_version ?? '—' }}
          </dd>
          <dt class="text-[var(--muted)]">{{ t('admin.cols.heartbeat') }}</dt>
          <dd class="tabular">{{ when(detail.last_heartbeat_at) }}</dd>
          <dt class="text-[var(--muted)]">{{ t('admin.config') }}</dt>
          <dd class="tabular">{{ `v${detail.config_version}` }}</dd>
          <dt class="text-[var(--muted)]">{{ t('admin.clockSkew') }}</dt>
          <dd class="tabular">{{ `${detail.clock_skew_ms ?? '—'} ms` }}</dd>
          <dt class="text-[var(--muted)]">{{ t('admin.ip') }}</dt>
          <dd class="tabular">{{ detail.ip ?? '—' }}</dd>
        </dl>
        <div class="grid grid-cols-3 gap-2" data-testid="admin-device-metrics">
          <div
            v-for="m in tiles"
            :key="m.key"
            class="rounded-[var(--radius-control)] bg-[var(--surface-2)] p-3"
          >
            <p class="tabular text-[18px] font-semibold">{{ m.value }}</p>
            <p class="text-small text-[var(--muted)]">{{ t(`admin.metric.${m.key}`) }}</p>
          </div>
        </div>
        <section>
          <h3 class="mb-2 font-semibold">{{ t('settings.tabs.devices') }}</h3>
          <ul class="flex flex-col gap-1.5">
            <li v-for="c in detail.cameras" :key="c.id" class="flex items-center gap-2">
              <Badge
                :tone="
                  c.status === 'online' ? 'success' : c.status === 'offline' ? 'danger' : 'neutral'
                "
                >{{ t(`settings.devices.camera.${c.status}`) }}</Badge
              >
              <span class="flex-1 truncate">{{ c.name }}</span>
              <span class="tabular text-small text-[var(--muted)]">{{
                when(c.last_frame_at)
              }}</span>
            </li>
            <li v-if="!detail.cameras.length" class="text-[var(--muted)]">
              {{ t('settings.devices.noCameras') }}
            </li>
          </ul>
        </section>
        <section>
          <h3 class="mb-2 font-semibold">{{ t('admin.commands') }}</h3>
          <div class="grid grid-cols-2 gap-2">
            <Button
              v-for="c in COMMANDS"
              :key="c.type"
              :icon="c.icon"
              :loading="sending === c.type"
              :data-testid="`admin-cmd-${c.type}`"
              @click="send(c.type)"
            >
              {{ t(`admin.command.${c.type}`) }}
            </Button>
          </div>
        </section>
      </div>
      <ErrorState v-else compact @retry="open && show(open)" />
    </Drawer>
  </div>
</template>
