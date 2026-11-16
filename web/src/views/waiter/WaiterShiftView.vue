<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import type { Zone } from '@/api/types'
import { zonesApi } from '@/api/venues'
import LocaleSwitch from '@/components/LocaleSwitch.vue'
import Button from '@/components/ui/Button.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import Icon from '@/components/ui/Icon.vue'
import Switch from '@/components/ui/Switch.vue'
import { useClock } from '@/composables/useClock'
import { useInstallPrompt } from '@/composables/useInstallPrompt'
import { useVenueTime } from '@/composables/useVenueTime'
import { detachNativePush } from '@/mobile'
import { disableWebPush, enableWebPush, pushPermission } from '@/lib/push'
import { enableSound } from '@/lib/sound'
import { formatDuration } from '@/lib/time'
import { useAuthStore } from '@/stores/auth'
import { useHallStore } from '@/stores/hall'
import { useNotificationsStore } from '@/stores/notifications'
import { useOrgStore } from '@/stores/org'
import { useUiStore } from '@/stores/ui'
import { useVenueStore } from '@/stores/venue'
import { useWaiterStore } from '@/stores/waiter'

/** Shift, own KPIs and device settings (05 §3.9). */
const { t } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const ui = useUiStore()
const venues = useVenueStore()
const hall = useHallStore()
const waiter = useWaiterStore()
const notifications = useNotificationsStore()
const { now } = useClock()
const { time } = useVenueTime()
const install = useInstallPrompt()

const zones = ref<Zone[]>([])
const endOpen = ref(false)
const perm = ref(pushPermission())

const venueId = computed(() => venues.current?.id ?? 0)
const shift = computed(() => waiter.shift)
const elapsed = computed(() =>
  shift.value ? formatDuration((now.value - Date.parse(shift.value.started_at)) / 1000) : '',
)

onMounted(async () => {
  if (venueId.value) {
    try {
      zones.value = await zonesApi.list(venueId.value)
    } catch {
      /* optional */
    }
  }
})
watch(
  [venueId, () => waiter.shift?.id],
  () => {
    if (venueId.value) void waiter.loadKpi(venueId.value, venues.timezone)
  },
  { immediate: true },
)

const assignmentLines = computed(() => {
  const out: string[] = []
  for (const a of shift.value?.assignments ?? []) {
    if (a.zone_id) out.push(zones.value.find((z) => z.id === a.zone_id)?.name ?? `#${a.zone_id}`)
    if (a.table_id) out.push(hall.tables[a.table_id]?.number ?? `#${a.table_id}`)
  }
  return out
})

const minutes = (sec: number | null) => (sec === null ? '—' : formatDuration(sec))
const kpiCards = computed(() => {
  const k = waiter.kpi
  return [
    { key: 'accepted', value: k ? String(k.alerts_accepted) : '—' },
    { key: 'reaction', value: minutes(k?.response_avg_sec ?? null) },
    { key: 'served', value: k ? String(k.sessions_served) : '—' },
    { key: 'false', value: k ? String(k.false_alarms) : '—' },
  ]
})

async function start(): Promise<void> {
  try {
    await waiter.start(venueId.value)
    ui.toast(t('team.shifts.started'), 'success')
  } catch (e) {
    const err = e as { code?: string }
    ui.toast(
      err.code === 'conflict' ? t('team.shifts.alreadyRunning') : t('toast.serverError'),
      'error',
    )
    void waiter.load(venueId.value)
  }
}
async function end(): Promise<void> {
  try {
    await waiter.end()
    endOpen.value = false
    ui.toast(t('team.shifts.ended'), 'success')
  } catch {
    ui.toast(t('toast.serverError'), 'error')
  }
}

async function enablePush(): Promise<void> {
  const res = await enableWebPush()
  perm.value = pushPermission()
  ui.toast(
    res === 'enabled'
      ? t('waiter.push.enabled')
      : res === 'denied'
        ? t('waiter.push.denied')
        : res === 'no_key'
          ? t('waiter.push.noKey')
          : t('waiter.push.failed'),
    res === 'enabled' ? 'success' : 'info',
  )
}
async function toggleSound(on: boolean): Promise<void> {
  if (on) ui.setSound(await enableSound())
  else ui.setSound(false)
}
async function logout(): Promise<void> {
  await disableWebPush()
  await detachNativePush()
  await auth.logout()
  venues.reset()
  useOrgStore().reset()
  waiter.reset()
  notifications.reset()
  await router.replace('/login')
}
</script>

<template>
  <div class="flex flex-col gap-5" data-testid="waiter-shift">
    <!-- shift -->
    <section class="hv-surface overflow-hidden p-5">
      <template v-if="shift">
        <p class="flex items-center gap-2 text-small font-medium text-status-free">
          <span class="size-2 animate-pulse-wait rounded-full bg-status-free" />{{
            t('waiter.shiftOn')
          }}
        </p>
        <p
          class="tabular mt-1 text-[40px] leading-[44px] font-semibold tracking-[-0.03em]"
          data-testid="waiter-shift-elapsed"
        >
          {{ elapsed }}
        </p>
        <p class="text-[var(--muted)]">
          {{ t('team.shifts.since', { time: time(shift.started_at) }) }}
        </p>
        <Button class="mt-4" size="xl" block data-testid="waiter-shift-end" @click="endOpen = true">
          {{ t('waiter.endShift') }}
        </Button>
      </template>
      <template v-else>
        <p class="text-[18px] font-semibold">{{ t('waiter.shiftOff') }}</p>
        <p class="mt-1 text-[var(--muted)]">{{ t('waiter.startShiftText') }}</p>
        <Button
          class="mt-4"
          variant="primary"
          size="xl"
          block
          icon="play"
          :loading="waiter.busy"
          data-testid="waiter-shift-start"
          @click="start"
        >
          {{ t('waiter.startShift') }}
        </Button>
      </template>
    </section>

    <!-- KPIs -->
    <section v-if="waiter.kpiState !== 'unavailable'" data-testid="waiter-kpi">
      <h3 class="mb-2 font-semibold">{{ t('waiter.kpiTitle') }}</h3>
      <div class="grid grid-cols-2 gap-3">
        <div
          v-for="c in kpiCards"
          :key="c.key"
          class="hv-surface p-4"
          :data-testid="`waiter-kpi-${c.key}`"
        >
          <p class="tabular text-[28px] leading-8 font-semibold">{{ c.value }}</p>
          <p class="text-small text-[var(--muted)]">{{ t(`waiter.kpi.${c.key}`) }}</p>
        </div>
      </div>
    </section>

    <!-- assignments -->
    <section v-if="shift" class="hv-surface p-5" data-testid="waiter-assignments">
      <h3 class="font-semibold">{{ t('team.shifts.assignments') }}</h3>
      <p v-if="!assignmentLines.length" class="mt-1 text-[var(--muted)]">
        {{ t('waiter.noAssignments') }}
      </p>
      <ul v-else class="mt-3 flex flex-wrap gap-2">
        <li
          v-for="(l, i) in assignmentLines"
          :key="i"
          class="rounded-full bg-[var(--surface-2)] px-3 py-1.5 font-medium"
        >
          {{ l }}
        </li>
      </ul>
    </section>

    <!-- device -->
    <section class="hv-surface flex flex-col gap-5 p-5">
      <h3 class="font-semibold">{{ t('waiter.device') }}</h3>
      <div class="flex items-center justify-between gap-3" data-testid="waiter-push-row">
        <div>
          <p class="font-medium">{{ t('waiter.push.title') }}</p>
          <p class="text-small text-[var(--muted)]">{{ t(`waiter.push.state.${perm}`) }}</p>
        </div>
        <Button
          v-if="perm === 'default' || perm === 'granted'"
          size="sm"
          :data-testid="'waiter-push-enable'"
          @click="enablePush"
        >
          {{ perm === 'granted' ? t('waiter.push.refresh') : t('waiter.push.enable') }}
        </Button>
      </div>
      <Switch
        :model-value="ui.sound"
        :label="t('waiter.sound')"
        :description="t('waiter.soundHint')"
        testid="waiter-sound"
        @update:model-value="toggleSound"
      />
      <div v-if="install.available.value" class="flex items-center justify-between gap-3">
        <div>
          <p class="font-medium">{{ t('waiter.install') }}</p>
          <p class="text-small text-[var(--muted)]">{{ t('waiter.installHint') }}</p>
        </div>
        <Button size="sm" icon="download" data-testid="waiter-install" @click="install.install()">
          {{ t('waiter.installAction') }}
        </Button>
      </div>
      <div class="flex items-center justify-between gap-3">
        <span class="font-medium">{{ t('common.language') }}</span>
        <LocaleSwitch />
      </div>
    </section>

    <section class="flex items-center justify-between gap-3 px-1">
      <p class="truncate text-[var(--muted)]">
        <Icon name="user" :size="16" class="mr-1 inline align-[-3px]" />{{ auth.user?.name }}
      </p>
      <Button variant="ghost" icon="logout" data-testid="waiter-logout" @click="logout">
        {{ t('common.logout') }}
      </Button>
    </section>

    <ConfirmDialog
      :open="endOpen"
      :title="t('waiter.endShift')"
      :text="t('waiter.endShiftText')"
      :confirm-label="t('team.shifts.end')"
      :loading="waiter.busy"
      @cancel="endOpen = false"
      @confirm="end"
    />
  </div>
</template>
