<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import Icon from '@/components/ui/Icon.vue'
import { useHallStore } from '@/stores/hall'

/**
 * Link state of the hall data (05 §3.3). Live: nothing but a quiet dot. Lost socket or failed requests:
 * a visible "No connection to the server" chip while `hall-state` is polled every 10 s.
 */
const hall = useHallStore()
const { t } = useI18n()
const lost = computed(
  () => hall.connection === 'offline' || (hall.connection === 'polling' && hall.realtimeAvailable),
)
const polling = computed(() => hall.connection === 'polling' && !hall.realtimeAvailable)
</script>

<template>
  <div
    role="status"
    aria-live="polite"
    data-testid="connection-status"
    :data-state="hall.connection"
  >
    <span
      v-if="lost"
      class="inline-flex items-center gap-2 rounded-full bg-red-500/12 px-3 py-1 text-small font-medium text-red-700 dark:text-red-300"
      data-testid="connection-indicator"
    >
      <Icon name="wifiOff" :size="15" />
      {{ t('hall.noConnection') }}
      <span class="hidden font-normal opacity-80 sm:inline"
        >· {{ t('hall.noConnectionText') }}</span
      >
    </span>
    <span
      v-else-if="polling"
      class="inline-flex items-center gap-2 rounded-full bg-[var(--surface-2)] px-3 py-1 text-small text-[var(--muted)]"
      data-testid="connection-polling"
    >
      <Icon name="refresh" :size="14" />
      {{ t('hall.polling') }}
    </span>
    <span
      v-else
      class="inline-flex items-center gap-2 text-small text-[var(--muted)]"
      data-testid="connection-live"
    >
      <span class="size-2 rounded-full bg-status-free" aria-hidden="true" />
      {{ t('hall.live') }}
    </span>
  </div>
</template>
