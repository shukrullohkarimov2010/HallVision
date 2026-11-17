<script setup lang="ts">
import { useIntervalFn } from '@vueuse/core'
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { toApiError } from '@/api/errors'
import type { HallState } from '@/api/types'
import { hallApi } from '@/api/venues'
import StatusBadge from '@/components/hall/StatusBadge.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { formatDuration } from '@/lib/time'
import { useSetupStore, type StepId } from '@/stores/setup'
import { useUiStore } from '@/stores/ui'

/**
 * Step 6: verification. A 10 minute observation run shows live table statuses; the owner compares them with
 * the real room and confirms, which stamps `onboarded_at` on the venue (05 §3.6).
 */
const props = defineProps<{ venueId: number }>()
const emit = defineEmits<{ goto: [step: StepId] }>()
const { t } = useI18n()
const setup = useSetupStore()
const ui = useUiStore()
const router = useRouter()

const RUN_SEC = 600
const running = ref(false)
const remaining = ref(RUN_SEC)
const state = ref<HallState | null>(null)
const failed = ref(false)
const finishing = ref(false)

const checks = computed(() => [
  { id: 1 as StepId, ok: setup.done[1], label: t('setup.step6.checks.device') },
  { id: 2 as StepId, ok: setup.done[2], label: t('setup.step6.checks.cameras') },
  { id: 3 as StepId, ok: setup.done[3], label: t('setup.step6.checks.tables') },
  {
    id: 4 as StepId,
    ok: setup.done[4],
    label: t('setup.step6.checks.rois', { n: setup.tablesWithoutRoi.length }),
  },
])
const ready = computed(() => checks.value.every((c) => c.ok))
const tables = computed(() =>
  [...(state.value?.tables ?? [])].sort((a, b) =>
    a.number.localeCompare(b.number, undefined, { numeric: true }),
  ),
)

async function refresh(): Promise<void> {
  try {
    state.value = await hallApi.state(props.venueId)
    failed.value = false
  } catch {
    failed.value = true
  }
}

const poll = useIntervalFn(
  () => {
    remaining.value = Math.max(0, remaining.value - 3)
    void refresh()
    if (remaining.value === 0) stop()
  },
  3000,
  { immediate: false },
)

function start(): void {
  running.value = true
  remaining.value = RUN_SEC
  void refresh()
  poll.resume()
}
function stop(): void {
  running.value = false
  poll.pause()
}

async function finish(): Promise<void> {
  finishing.value = true
  try {
    await setup.markOnboarded()
    stop()
    ui.toast(t('setup.step6.done'), 'success')
    await router.push(`/venues/${props.venueId}/hall`)
  } catch (e) {
    ui.toast(toApiError(e).message || t('errors.server_error'), 'error')
  } finally {
    finishing.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-6">
    <section class="hv-surface p-5">
      <h3 class="font-semibold">{{ t('setup.step6.checklist') }}</h3>
      <ul class="mt-3 grid gap-2 sm:grid-cols-2">
        <li v-for="c in checks" :key="c.id" class="flex items-center gap-3 rounded-lg px-1 py-1">
          <span
            class="grid size-6 shrink-0 place-items-center rounded-full"
            :class="
              c.ok
                ? 'bg-green-500/15 text-green-600 dark:text-green-400'
                : 'bg-brand/15 text-amber-700 dark:text-brand'
            "
          >
            <Icon :name="c.ok ? 'check' : 'alert'" :size="14" />
          </span>
          <span class="flex-1">{{ c.label }}</span>
          <Button v-if="!c.ok" size="sm" variant="ghost" @click="emit('goto', c.id)">{{
            t('setup.step6.fix')
          }}</Button>
        </li>
      </ul>
    </section>

    <section class="hv-surface p-5">
      <div class="flex flex-wrap items-center gap-3">
        <div class="min-w-0 flex-1">
          <h3 class="font-semibold">{{ t('setup.step6.runTitle') }}</h3>
          <p class="text-body text-[var(--muted)]">{{ t('setup.step6.runText') }}</p>
        </div>
        <output
          v-if="running"
          class="tabular text-[28px] leading-none font-semibold"
          data-testid="testrun-timer"
        >
          {{ formatDuration(remaining) }}
        </output>
        <Button
          v-if="!running"
          variant="primary"
          icon="play"
          :disabled="!ready"
          data-testid="testrun-start"
          @click="start"
        >
          {{ t('setup.step6.start') }}
        </Button>
        <Button v-else variant="secondary" @click="stop">{{ t('setup.step6.stop') }}</Button>
      </div>

      <div v-if="running || state" class="mt-5" data-testid="testrun-live">
        <p v-if="failed" class="mb-3 text-small text-amber-700 dark:text-amber-300" role="status">
          {{ t('hall.noConnection') }}
        </p>
        <div class="mb-4 flex flex-wrap gap-2" aria-live="polite">
          <Badge v-if="state?.devices" :tone="state.devices.offline ? 'danger' : 'success'">
            {{
              t('setup.step6.devices', {
                online: state.devices.online,
                offline: state.devices.offline,
              })
            }}
          </Badge>
        </div>
        <ul class="grid grid-cols-2 gap-2 sm:grid-cols-3 lg:grid-cols-4">
          <li
            v-for="tb in tables"
            :key="tb.id"
            class="flex items-center justify-between gap-2 rounded-[var(--radius-control)] border border-[var(--line)] px-3 py-2"
            :data-testid="`testrun-table-${tb.number}`"
          >
            <span class="tabular font-semibold">{{ tb.number }}</span>
            <StatusBadge :status="tb.status" size="sm" />
          </li>
        </ul>
        <p class="mt-4 text-small text-[var(--muted)]">{{ t('setup.step6.compare') }}</p>
      </div>

      <div class="mt-5 flex flex-wrap gap-3 border-t border-[var(--line)] pt-5">
        <Button
          variant="primary"
          icon="check"
          :loading="finishing"
          :disabled="!ready"
          data-testid="testrun-finish"
          @click="finish"
        >
          {{ t('setup.step6.finish') }}
        </Button>
        <p
          v-if="setup.settings?.onboarded_at"
          class="self-center text-small text-green-700 dark:text-green-400"
        >
          {{ t('setup.step6.alreadyDone') }}
        </p>
      </div>
    </section>
  </div>
</template>
