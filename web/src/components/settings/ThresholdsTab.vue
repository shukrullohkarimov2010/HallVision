<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '@/api/errors'
import type { Thresholds, VenueSettings } from '@/api/types'
import { venuesApi } from '@/api/venues'
import ErrorState from '@/components/ui/ErrorState.vue'
import SaveBar from '@/components/ui/SaveBar.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import Switch from '@/components/ui/Switch.vue'
import Button from '@/components/ui/Button.vue'
import { sameJson, THRESHOLD_META, type ThresholdKey } from '@/lib/units'
import { useUiStore } from '@/stores/ui'
import ThresholdSlider from './ThresholdSlider.vue'

const props = defineProps<{ venueId: number }>()
const { t } = useI18n()
const ui = useUiStore()

const loading = ref(true)
const failed = ref(false)
const saving = ref(false)
const serverError = ref<string | null>(null)
const saved = ref<{ thresholds: Thresholds; use_tableware: boolean } | null>(null)
const draft = ref<{ thresholds: Thresholds; use_tableware: boolean } | null>(null)

const groups: { id: string; keys: ThresholdKey[] }[] = [
  {
    id: 'presence',
    keys: ['seat_confirm_sec', 'leave_confirm_sec', 'free_confirm_sec', 'serve_confirm_sec'],
  },
  { id: 'alerts', keys: ['wait_threshold_sec', 'cleaning_sla_sec', 'long_stay_sec'] },
  { id: 'system', keys: ['unknown_after_sec', 'manual_hold_sec'] },
]
const meta = (k: ThresholdKey) => THRESHOLD_META.find((m) => m.key === k)!

const dirty = computed(() => !!draft.value && !sameJson(draft.value, saved.value))
const allDefault = computed(
  () => !draft.value || THRESHOLD_META.every((m) => draft.value!.thresholds[m.key] === m.def),
)

async function load(): Promise<void> {
  loading.value = true
  failed.value = false
  try {
    const s: VenueSettings = await venuesApi.settings(props.venueId)
    saved.value = { thresholds: { ...s.thresholds }, use_tableware: s.use_tableware }
    draft.value = { thresholds: { ...s.thresholds }, use_tableware: s.use_tableware }
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)

function discard(): void {
  if (saved.value)
    draft.value = {
      thresholds: { ...saved.value.thresholds },
      use_tableware: saved.value.use_tableware,
    }
  serverError.value = null
}
function resetAll(): void {
  if (!draft.value) return
  for (const m of THRESHOLD_META) draft.value.thresholds[m.key] = m.def
}

async function save(): Promise<void> {
  if (!draft.value || saving.value) return
  saving.value = true
  serverError.value = null
  try {
    const s = await venuesApi.updateSettings(props.venueId, {
      thresholds: draft.value.thresholds,
      use_tableware: draft.value.use_tableware,
    })
    const next = {
      thresholds: { ...(s?.thresholds ?? draft.value.thresholds) },
      use_tableware: s?.use_tableware ?? draft.value.use_tableware,
    }
    saved.value = next
    draft.value = { thresholds: { ...next.thresholds }, use_tableware: next.use_tableware }
    ui.toast(t('common.saved'), 'success')
  } catch (e) {
    const err = toApiError(e)
    serverError.value = err.message || t('errors.server_error')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-5" data-testid="settings-thresholds">
    <ErrorState v-if="failed" @retry="load" />
    <div v-else-if="loading || !draft" class="hv-surface flex flex-col gap-4 p-5">
      <Skeleton v-for="i in 4" :key="i" block height="56px" />
    </div>
    <template v-else>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <p class="max-w-xl text-[var(--muted)]">{{ t('settings.thresholds.intro') }}</p>
        <Button
          variant="ghost"
          size="sm"
          :disabled="allDefault"
          data-testid="settings-thresholds-reset-all"
          @click="resetAll"
        >
          {{ t('settings.thresholds.resetAll') }}
        </Button>
      </div>

      <section v-for="g in groups" :key="g.id" class="hv-surface px-5">
        <h3 class="pt-4 font-semibold">{{ t(`settings.thresholds.group.${g.id}`) }}</h3>
        <div class="divide-y divide-[var(--line)]">
          <ThresholdSlider
            v-for="k in g.keys"
            :key="k"
            v-model="draft.thresholds[k]"
            :label="t(`settings.thresholds.${k}.label`)"
            :hint="t(`settings.thresholds.${k}.hint`)"
            :min="meta(k).min"
            :max="meta(k).max"
            :step="meta(k).step"
            :def="meta(k).def"
            :testid="
              k === 'wait_threshold_sec'
                ? 'settings-threshold-wait'
                : `settings-threshold-${k.replace(/_sec$/, '').replace(/_/g, '-')}`
            "
          />
        </div>
      </section>

      <section class="hv-surface p-5">
        <Switch
          v-model="draft.use_tableware"
          :label="t('settings.thresholds.tableware')"
          :description="t('settings.thresholds.tablewareHint')"
          testid="settings-use-tableware"
        />
      </section>

      <SaveBar
        :dirty="dirty"
        :saving="saving"
        :error="serverError"
        @save="save"
        @discard="discard"
      />
    </template>
  </div>
</template>
