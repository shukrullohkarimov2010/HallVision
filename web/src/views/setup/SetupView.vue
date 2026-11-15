<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import { toApiError } from '@/api/errors'
import type { EdgeDevice } from '@/api/types'
import { devicesApi } from '@/api/venues'
import CameraStep from '@/components/setup/CameraStep.vue'
import DeviceActivationCard from '@/components/setup/DeviceActivationCard.vue'
import FloorPlanEditor from '@/components/setup/FloorPlanEditor.vue'
import RoiEditor from '@/components/setup/RoiEditor.vue'
import TestRunStep from '@/components/setup/TestRunStep.vue'
import UniformPicker from '@/components/setup/UniformPicker.vue'
import Button from '@/components/ui/Button.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import Select from '@/components/ui/Select.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { STEP_IDS, useSetupStore, type StepId } from '@/stores/setup'
import { useUiStore } from '@/stores/ui'

/** Setup wizard (05 §3.6): six independent steps, progress derived from what already exists on the server. */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const setup = useSetupStore()
const ui = useUiStore()

const venueId = computed(() => Number(route.params.id))
const step = ref<StepId>(1)
let initial = true

async function load(): Promise<void> {
  await setup.load(venueId.value)
  if (initial || Number(route.query.step) === 0) {
    const asked = Number(route.query.step)
    step.value = (STEP_IDS as number[]).includes(asked) ? (asked as StepId) : setup.firstOpenStep
    initial = false
  }
}
watch(
  venueId,
  () => {
    initial = true
    void load()
  },
  { immediate: true },
)

function go(id: StepId): void {
  step.value = id
  void router.replace({ query: { ...route.query, step: String(id) } })
}

/* step 1 */
const deviceName = ref('')
const deviceError = ref<string | null>(null)
const creating = ref(false)
const toRemove = ref<EdgeDevice | null>(null)

async function addDevice(): Promise<void> {
  deviceError.value = null
  const name =
    deviceName.value.trim() || t('setup.step1.defaultName', { n: setup.devices.length + 1 })
  creating.value = true
  try {
    const created = await devicesApi.create(venueId.value, name)
    // the activation code is only returned now: keep it on the device until the agent activates
    setup.devices = [...setup.devices, created]
    deviceName.value = ''
  } catch (e) {
    const err = toApiError(e)
    if (err.status !== 402) deviceError.value = err.message || t('errors.server_error')
  } finally {
    creating.value = false
  }
}
async function removeDevice(): Promise<void> {
  const d = toRemove.value
  if (!d) return
  try {
    await devicesApi.remove(d.id)
    setup.devices = setup.devices.filter((x) => x.id !== d.id)
    toRemove.value = null
    ui.toast(t('common.deleted'), 'success')
  } catch (e) {
    ui.toast(toApiError(e).message || t('errors.server_error'), 'error')
  }
}
function deviceUpdated(d: EdgeDevice): void {
  const i = setup.devices.findIndex((x) => x.id === d.id)
  if (i >= 0) setup.devices[i] = d
}

/* step 4 */
const roiCameraId = ref<number | null>(null)
const roiCamera = computed(() => {
  const id = roiCameraId.value ?? setup.cameras[0]?.id
  return setup.cameras.find((c) => c.id === id) ?? null
})
const cameraOptions = computed(() => setup.cameras.map((c) => ({ value: c.id, label: c.name })))

const steps = computed(() =>
  STEP_IDS.map((id) => ({ id, title: t(`setup.step${id}.title`), done: setup.done[id] })),
)
const doneCount = computed(() => steps.value.filter((s) => s.done).length)
</script>

<template>
  <div
    class="mx-auto flex max-w-[1180px] flex-col gap-6 p-4 sm:p-6 lg:p-8"
    data-testid="setup-view"
  >
    <header class="flex flex-wrap items-end justify-between gap-3">
      <div>
        <h2 class="text-[22px] leading-[30px] font-semibold tracking-[-0.01em]">
          {{ t('setup.title') }}
        </h2>
        <p class="text-[var(--muted)]">{{ t('setup.subtitle') }}</p>
      </div>
      <p class="tabular text-body text-[var(--muted)]" aria-live="polite">
        {{ t('setup.progress', { done: doneCount, total: STEP_IDS.length }) }}
      </p>
    </header>

    <!-- stepper: a real sequence, so the markers are numbered -->
    <nav
      :aria-label="t('setup.title')"
      class="-mx-4 overflow-x-auto px-4 sm:mx-0 sm:px-0 [scrollbar-width:none]"
    >
      <ol class="flex min-w-max gap-1 sm:min-w-0">
        <li v-for="(s, i) in steps" :key="s.id" class="flex flex-1 items-center">
          <button
            type="button"
            class="group flex w-full items-center gap-3 rounded-[var(--radius-control)] px-3 py-2.5 text-left transition-colors hover:bg-[var(--surface-2)]"
            :class="
              step === s.id ? 'bg-[var(--surface)] shadow-[inset_0_-2px_0_var(--color-amber)]' : ''
            "
            :aria-current="step === s.id ? 'step' : undefined"
            :data-testid="`setup-step-${s.id}`"
            @click="go(s.id)"
          >
            <span
              class="tabular grid size-7 shrink-0 place-items-center rounded-full text-small font-semibold"
              :class="
                s.done
                  ? 'bg-green-500 text-white'
                  : step === s.id
                    ? 'bg-amber text-slate-950'
                    : 'bg-[var(--surface-2)] text-[var(--ink-2)]'
              "
            >
              <Icon v-if="s.done" name="check" :size="14" />
              <template v-else>{{ s.id }}</template>
            </span>
            <span
              class="text-body font-medium whitespace-nowrap"
              :class="step === s.id ? '' : 'text-[var(--ink-2)]'"
            >
              {{ s.title }}
            </span>
          </button>
          <span
            v-if="i < steps.length - 1"
            class="hidden h-px w-4 bg-[var(--line)] lg:block"
            aria-hidden="true"
          />
        </li>
      </ol>
    </nav>

    <ErrorState v-if="setup.error" @retry="load" />
    <div
      v-else-if="
        setup.loading && !setup.devices.length && !setup.cameras.length && !setup.tables.length
      "
      class="grid gap-4"
    >
      <Skeleton block height="112px" />
      <Skeleton block height="256px" />
    </div>

    <template v-else>
      <section
        :aria-labelledby="`step-title-${step}`"
        class="flex flex-col gap-4"
        :data-testid="`setup-panel-${step}`"
      >
        <div>
          <h3 :id="`step-title-${step}`" class="text-title font-semibold">
            {{ t(`setup.step${step}.title`) }}
          </h3>
          <p class="max-w-prose text-[var(--muted)]">{{ t(`setup.step${step}.text`) }}</p>
        </div>

        <!-- 1. device -->
        <template v-if="step === 1">
          <EmptyState
            v-if="!setup.devices.length"
            :title="t('setup.step1.emptyTitle')"
            :text="t('setup.step1.emptyText')"
            icon="cpu"
          />
          <DeviceActivationCard
            v-for="d in setup.devices"
            :key="d.id"
            :device="d"
            @updated="deviceUpdated"
            @remove="toRemove = $event"
          />
          <form
            class="hv-surface flex flex-wrap items-end gap-3 p-4"
            novalidate
            @submit.prevent="addDevice"
          >
            <Input
              v-model="deviceName"
              :label="t('setup.step1.name')"
              :placeholder="t('setup.step1.namePlaceholder')"
              class="min-w-56 flex-1"
              testid="device-name"
              :error="deviceError ?? undefined"
            />
            <Button
              type="submit"
              variant="primary"
              icon="plus"
              :loading="creating"
              data-testid="setup-add-device"
            >
              {{ t('setup.step1.add') }}
            </Button>
          </form>
        </template>

        <!-- 2. cameras -->
        <CameraStep v-else-if="step === 2" :venue-id="venueId" />

        <!-- 3. hall and tables -->
        <FloorPlanEditor v-else-if="step === 3" :venue-id="venueId" />

        <!-- 4. ROI -->
        <template v-else-if="step === 4">
          <EmptyState
            v-if="!setup.cameras.length"
            :title="t('setup.step4.needCamera')"
            icon="video"
          >
            <Button @click="go(2)">{{ t('setup.step2.title') }}</Button>
          </EmptyState>
          <EmptyState
            v-else-if="!setup.tables.length"
            :title="t('setup.step4.needTables')"
            icon="floor"
          >
            <Button @click="go(3)">{{ t('setup.step3.title') }}</Button>
          </EmptyState>
          <template v-else-if="roiCamera">
            <div v-if="cameraOptions.length > 1" class="max-w-xs">
              <Select
                :model-value="roiCamera.id"
                :label="t('setup.step4.camera')"
                :options="cameraOptions"
                testid="roi-camera"
                @update:model-value="roiCameraId = $event as number"
              />
            </div>
            <RoiEditor :key="roiCamera.id" :camera="roiCamera" />
          </template>
        </template>

        <!-- 5. staff -->
        <UniformPicker v-else-if="step === 5" :venue-id="venueId" />

        <!-- 6. verification -->
        <TestRunStep v-else :venue-id="venueId" @goto="go" />
      </section>

      <footer class="flex justify-between border-t border-[var(--line)] pt-4">
        <Button
          v-if="step > 1"
          variant="ghost"
          icon="chevronLeft"
          @click="go((step - 1) as StepId)"
        >
          {{ t('common.back') }}
        </Button>
        <span v-else />
        <Button
          v-if="step < 6"
          variant="secondary"
          data-testid="setup-next"
          @click="go((step + 1) as StepId)"
        >
          {{ t('common.next') }}
          <Icon name="chevronRight" :size="16" />
        </Button>
      </footer>
    </template>

    <ConfirmDialog
      :open="toRemove !== null"
      :title="t('setup.step1.deleteTitle')"
      :text="t('setup.step1.deleteText', { name: toRemove?.name ?? '' })"
      :confirm-label="t('common.delete')"
      danger
      @cancel="toRemove = null"
      @confirm="removeDevice"
    />
  </div>
</template>
