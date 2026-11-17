<script setup lang="ts">
import { useClipboard, useIntervalFn } from '@vueuse/core'
import { computed, onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '@/api/errors'
import type { EdgeDevice } from '@/api/types'
import { devicesApi } from '@/api/venues'
import QrCode from '@/components/QrCode.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import { useVenueTime } from '@/composables/useVenueTime'
import { useUiStore } from '@/stores/ui'

/**
 * One edge device: shows the one-time activation code (TTL 24 h) with the CLI command and a QR,
 * and polls the status every 3 s until the agent reports `online` (05 §3.6, step 1).
 */
const props = defineProps<{ device: EdgeDevice }>()
const emit = defineEmits<{ updated: [device: EdgeDevice]; remove: [device: EdgeDevice] }>()
const { t } = useI18n()
const ui = useUiStore()
const { dateTime } = useVenueTime()
const { copy, copied } = useClipboard({ copiedDuring: 1600 })

const live = ref<EdgeDevice>(props.device)
const code = computed(() => live.value.activation_code ?? props.device.activation_code ?? null)
const prompt = '$ '
const command = computed(() => `hv-edge activate --code ${code.value ?? ''}`)
const waiting = computed(() => live.value.status === 'pending' || !live.value.activated)
const tone = computed(() =>
  live.value.status === 'online'
    ? 'success'
    : live.value.status === 'offline'
      ? 'danger'
      : 'warning',
)

async function poll(): Promise<void> {
  try {
    const fresh = await devicesApi.show(live.value.id)
    // the code is only returned once, at creation: keep it while the device is still waiting
    live.value = { ...fresh, activation_code: live.value.activation_code ?? fresh.activation_code }
    emit('updated', live.value)
  } catch (e) {
    if (toApiError(e).status === 404) pause()
  }
}

const { pause } = useIntervalFn(poll, 3000, { immediate: true, immediateCallback: false })
onBeforeUnmount(pause)

async function copyCode(): Promise<void> {
  if (!code.value) return
  await copy(code.value)
  ui.toast(t('common.copied'), 'success')
}
</script>

<template>
  <article class="hv-surface overflow-hidden" :data-testid="`device-card-${device.id}`">
    <header class="flex flex-wrap items-center gap-3 px-5 py-4">
      <span
        class="grid size-9 place-items-center rounded-lg bg-[var(--surface-2)] text-[var(--ink-2)]"
      >
        <Icon name="cpu" />
      </span>
      <div class="min-w-0 flex-1">
        <h3 class="truncate font-semibold">{{ live.name }}</h3>
        <p v-if="live.agent_version" class="text-small text-[var(--muted)]">
          {{ t('setup.step1.agent', { version: live.agent_version }) }}
        </p>
      </div>
      <Badge :tone="tone" data-testid="device-status">
        <span
          class="size-1.5 rounded-full bg-current"
          :class="live.status === 'online' ? '' : waiting ? 'animate-pulse-wait' : ''"
        />
        {{ t(`setup.step1.status.${live.status}`) }}
      </Badge>
      <Button
        variant="ghost"
        size="sm"
        icon="trash"
        :aria-label="t('common.delete')"
        @click="emit('remove', live)"
      />
    </header>

    <div
      v-if="waiting && code"
      class="grid gap-6 border-t border-[var(--line)] p-5 md:grid-cols-[1fr_auto]"
    >
      <div class="flex min-w-0 flex-col gap-4">
        <div>
          <p class="text-small font-medium text-[var(--ink-2)]">{{ t('setup.step1.code') }}</p>
          <div class="mt-1.5 flex flex-wrap items-center gap-3">
            <output
              data-testid="setup-activation-code"
              class="tabular rounded-xl border border-brand/50 bg-brand/10 px-4 py-2 text-[34px] leading-[44px] font-semibold tracking-[0.22em] select-all"
            >
              {{ code }}
            </output>
            <Button
              size="sm"
              :icon="copied ? 'check' : 'copy'"
              data-testid="setup-copy-code"
              @click="copyCode"
            >
              {{ copied ? t('common.copied') : t('common.copy') }}
            </Button>
          </div>
          <p class="mt-2 text-small text-[var(--muted)]">
            {{ t('setup.step1.ttl') }}
            <span v-if="live.activation_expires_at">
              · {{ t('setup.step1.until', { when: dateTime(live.activation_expires_at) }) }}
            </span>
          </p>
        </div>

        <div>
          <p class="text-small font-medium text-[var(--ink-2)]">
            {{ t('setup.step1.instruction') }}
          </p>
          <pre
            data-testid="setup-command"
            class="mt-1.5 overflow-x-auto rounded-lg bg-[#0B1220] px-3.5 py-2.5 text-[13px] text-[#E6EBF5]"
          ><code>{{ prompt }}{{ command }}</code></pre>
        </div>

        <p class="flex items-center gap-2 text-body text-[var(--muted)]">
          <span class="size-2 animate-pulse-wait rounded-full bg-brand" aria-hidden="true" />
          {{ t('setup.step1.waiting') }}
        </p>
      </div>
      <div class="flex flex-col items-center gap-2">
        <QrCode :value="code" :size="140" :label="t('setup.step1.qr')" />
        <span class="text-small text-[var(--muted)]">{{ t('setup.step1.qr') }}</span>
      </div>
    </div>

    <dl
      v-else
      class="grid grid-cols-2 gap-x-6 gap-y-3 border-t border-[var(--line)] p-5 text-body sm:grid-cols-4"
    >
      <div>
        <dt class="text-small text-[var(--muted)]">{{ t('setup.step1.lastSeen') }}</dt>
        <dd class="tabular">
          {{ live.last_heartbeat_at ? dateTime(live.last_heartbeat_at) : t('common.never') }}
        </dd>
      </div>
      <div>
        <dt class="text-small text-[var(--muted)]">{{ t('setup.step1.model') }}</dt>
        <dd>{{ live.model_version ?? '—' }}</dd>
      </div>
      <div>
        <dt class="text-small text-[var(--muted)]">{{ t('setup.step1.cameras') }}</dt>
        <dd>{{ live.cameras_count ?? 0 }}</dd>
      </div>
      <div v-if="live.clock_skew_alert">
        <dt class="text-small text-[var(--muted)]">{{ t('setup.step1.clock') }}</dt>
        <dd class="text-amber-700 dark:text-amber-300">{{ t('setup.step1.clockSkew') }}</dd>
      </div>
    </dl>
  </article>
</template>
