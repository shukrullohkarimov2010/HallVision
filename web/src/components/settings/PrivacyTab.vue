<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { fieldErrors, toApiError } from '@/api/errors'
import type { VenuePrivacy } from '@/api/types'
import { venuesApi } from '@/api/venues'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import SaveBar from '@/components/ui/SaveBar.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import Switch from '@/components/ui/Switch.vue'
import { sameJson } from '@/lib/units'
import { useOrgStore } from '@/stores/org'
import { useUiStore } from '@/stores/ui'

const props = defineProps<{ venueId: number }>()
const { t } = useI18n()
const ui = useUiStore()
const org = useOrgStore()

const loading = ref(true)
const failed = ref(false)
const saving = ref(false)
const serverError = ref<string | null>(null)
const saved = ref<VenuePrivacy | null>(null)
const draft = ref<VenuePrivacy | null>(null)
const retention = ref<string | number>(30)
const retentionError = ref('')
const blurAsk = ref(false)
const understood = ref(false)
/** Set after the user confirms switching blur off; sent once with the save. */
const responsibilityConfirmed = ref(false)

const clipsAvailable = computed(() => org.feature('clips'))
const dirty = computed(() => !!draft.value && !sameJson(draft.value, saved.value))

async function load(): Promise<void> {
  loading.value = true
  failed.value = false
  try {
    const p = await venuesApi.privacy(props.venueId)
    saved.value = { ...p }
    draft.value = { ...p }
    retention.value = p.clip_retention_days
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)

function onBlur(on: boolean): void {
  if (!draft.value) return
  if (on) {
    draft.value.blur_faces = true
    responsibilityConfirmed.value = false
    return
  }
  understood.value = false
  blurAsk.value = true
}
function confirmBlurOff(): void {
  if (!draft.value) return
  draft.value.blur_faces = false
  responsibilityConfirmed.value = true
  blurAsk.value = false
}

function discard(): void {
  if (!saved.value) return
  draft.value = { ...saved.value }
  retention.value = saved.value.clip_retention_days
  retentionError.value = ''
  responsibilityConfirmed.value = false
}

async function save(): Promise<void> {
  if (!draft.value || saving.value) return
  const days = Number(retention.value)
  if (!Number.isInteger(days) || days < 7 || days > 90) {
    retentionError.value = t('validation.range', { min: 7, max: 90 })
    return
  }
  retentionError.value = ''
  draft.value.clip_retention_days = days
  saving.value = true
  serverError.value = null
  try {
    const p = await venuesApi.updatePrivacy(props.venueId, {
      ...draft.value,
      ...(draft.value.blur_faces === false ? { confirm_responsibility: true } : {}),
    })
    const next = p ?? draft.value
    saved.value = { ...next }
    draft.value = { ...next }
    responsibilityConfirmed.value = false
    ui.toast(t('common.saved'), 'success')
  } catch (e) {
    const err = toApiError(e)
    retentionError.value = fieldErrors(err).clip_retention_days ?? ''
    serverError.value = err.message || t('errors.server_error')
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-5" data-testid="settings-privacy">
    <ErrorState v-if="failed" @retry="load" />
    <div v-else-if="loading || !draft" class="hv-surface flex flex-col gap-4 p-5">
      <Skeleton v-for="i in 3" :key="i" block height="52px" />
    </div>
    <template v-else>
      <p
        v-if="!clipsAvailable"
        class="flex items-start gap-3 rounded-[var(--radius-panel)] border border-amber/40 bg-amber/10 p-4"
        data-testid="settings-privacy-no-clips"
      >
        <Icon name="lock" class="mt-0.5 text-amber-600" />
        <span>{{ t('settings.privacy.noClips') }}</span>
      </p>

      <section class="hv-surface flex flex-col gap-5 p-5">
        <Switch
          v-model="draft.clips_enabled"
          :label="t('settings.privacy.clips')"
          :description="t('settings.privacy.clipsHint')"
          :disabled="!clipsAvailable"
          testid="settings-clips-enabled"
        />
        <div class="border-t border-[var(--line)] pt-5">
          <Switch
            :model-value="draft.blur_faces"
            :label="t('settings.privacy.blur')"
            :description="t('settings.privacy.blurHint')"
            :disabled="!draft.clips_enabled || !clipsAvailable"
            testid="settings-blur-faces"
            @update:model-value="onBlur"
          />
          <p
            v-if="!draft.blur_faces"
            class="mt-3 flex items-start gap-2 text-small text-red-700 dark:text-red-400"
            role="status"
          >
            <Icon name="alert" :size="16" class="mt-0.5" />
            {{ t('settings.privacy.blurOffWarning') }}
          </p>
        </div>
        <div class="max-w-xs border-t border-[var(--line)] pt-5">
          <Input
            v-model="retention"
            type="number"
            inputmode="numeric"
            :min="7"
            :max="90"
            :label="t('settings.privacy.retention')"
            :hint="t('settings.privacy.retentionHint')"
            :error="retentionError"
            :disabled="!draft.clips_enabled || !clipsAvailable"
            testid="settings-retention"
          />
        </div>
      </section>

      <SaveBar
        :dirty="dirty || Number(retention) !== draft.clip_retention_days"
        :saving="saving"
        :error="serverError"
        @save="save"
        @discard="discard"
      />
    </template>

    <ConfirmDialog
      :open="blurAsk"
      :title="t('settings.privacy.blurOffTitle')"
      :text="t('settings.privacy.blurOffText')"
      :confirm-label="t('settings.privacy.blurOffConfirm')"
      :confirm-disabled="!understood"
      danger
      testid="settings-blur-confirm"
      @cancel="blurAsk = false"
      @confirm="confirmBlurOff"
    >
      <label class="mt-4 flex cursor-pointer items-start gap-2.5">
        <input
          v-model="understood"
          type="checkbox"
          class="mt-0.5 size-4 accent-red-600"
          data-testid="settings-blur-understood"
        />
        <span class="text-body">{{ t('settings.privacy.blurOffCheck') }}</span>
      </label>
    </ConfirmDialog>
  </div>
</template>
