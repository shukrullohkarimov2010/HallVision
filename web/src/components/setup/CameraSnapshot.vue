<script setup lang="ts">
import { onMounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useSnapshot } from '@/composables/useSnapshot'
import { useVenueTime } from '@/composables/useVenueTime'

/** Preview of the last frame of a camera with a "take a new one" button (05 §3.6 step 2). */
const props = defineProps<{ cameraId: number }>()
const emit = defineEmits<{ ready: [url: string] }>()
const { t } = useI18n()
const { dateTime } = useVenueTime()
const snap = useSnapshot(() => props.cameraId)

onMounted(() => void snap.loadExisting())
watch(
  () => props.cameraId,
  () => void snap.loadExisting(),
)
watch(snap.url, (u) => u && emit('ready', u))

defineExpose({ request: snap.request })
</script>

<template>
  <div class="flex flex-col gap-3" data-testid="camera-snapshot">
    <div
      class="relative aspect-video overflow-hidden rounded-[var(--radius-panel)] border border-[var(--line)] bg-[#0B1220]"
    >
      <img
        v-if="snap.url.value"
        :src="snap.url.value"
        :alt="t('setup.step2.snapshotAlt')"
        class="size-full object-contain"
        data-testid="snapshot-image"
      />
      <div
        v-else
        class="absolute inset-0 grid place-items-center text-center text-small text-[#8592ab]"
      >
        <span class="flex flex-col items-center gap-2">
          <Icon name="video" :size="28" />
          {{ t('setup.step2.noSnapshot') }}
        </span>
      </div>
      <div
        v-if="snap.state.value === 'waiting'"
        class="absolute inset-0 grid place-items-center bg-[#0B1220]/70 text-[#E6EBF5]"
        role="status"
      >
        <span class="flex items-center gap-2">
          <span
            class="size-4 animate-spin rounded-full border-2 border-current border-r-transparent"
          />
          {{ t('setup.step2.snapshotWaiting') }}
        </span>
      </div>
    </div>
    <div class="flex flex-wrap items-center gap-3">
      <Button
        icon="refresh"
        :loading="snap.state.value === 'waiting'"
        data-testid="snapshot-request"
        @click="snap.request()"
      >
        {{ snap.url.value ? t('setup.step2.snapshotAgain') : t('setup.step2.snapshot') }}
      </Button>
      <span v-if="snap.takenAt.value" class="text-small text-[var(--muted)]">
        {{ t('setup.step2.takenAt', { when: dateTime(snap.takenAt.value) }) }}
      </span>
      <span
        v-if="snap.state.value === 'timeout'"
        class="text-small text-amber-700 dark:text-amber-300"
        role="alert"
      >
        {{ t('setup.step2.snapshotTimeout') }}
      </span>
      <span v-if="snap.state.value === 'error'" class="text-small text-red-600" role="alert">
        {{ t('errors.server_error') }}
      </span>
    </div>
  </div>
</template>
