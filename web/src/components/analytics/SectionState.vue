<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { ApiError } from '@/api/errors'
import ErrorState from '@/components/ui/ErrorState.vue'
import Icon from '@/components/ui/Icon.vue'
import Skeleton from '@/components/ui/Skeleton.vue'

/**
 * Shared states of an analytics section (05 section 3.4): skeleton while loading, a history hint for 402,
 * an error with retry, an illustrated "no data for the period", otherwise the content.
 */
defineProps<{ loading: boolean; error: ApiError | null; empty: boolean }>()
const emit = defineEmits<{ retry: [] }>()
const { t } = useI18n()
</script>

<template>
  <div v-if="loading" class="flex flex-col gap-4" data-testid="analytics-loading">
    <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
      <Skeleton v-for="i in 4" :key="i" block height="92px" />
    </div>
    <Skeleton block height="300px" />
  </div>
  <div
    v-else-if="error && error.status === 402"
    class="hv-surface flex items-start gap-3 p-5"
    data-testid="analytics-history-limit"
  >
    <Icon name="lock" class="mt-0.5 text-amber-600" />
    <div>
      <p class="font-semibold">{{ t('analytics.beyondHistory') }}</p>
      <p class="text-[var(--muted)]">{{ t('analytics.beyondHistoryText') }}</p>
    </div>
  </div>
  <ErrorState v-else-if="error" @retry="emit('retry')" />
  <div
    v-else-if="empty"
    class="hv-surface flex flex-col items-center gap-3 px-6 py-14 text-center"
    data-testid="analytics-empty"
  >
    <svg width="88" height="56" viewBox="0 0 88 56" fill="none" aria-hidden="true">
      <path d="M4 52h80" stroke="var(--line-strong)" stroke-width="2" stroke-linecap="round" />
      <path
        d="M8 40c10-2 14-14 24-14s14 10 24 8 14-20 24-22"
        stroke="var(--line-strong)"
        stroke-width="2.5"
        stroke-linecap="round"
        stroke-dasharray="2 6"
      />
      <circle cx="80" cy="12" r="4" fill="var(--color-amber)" />
    </svg>
    <p class="text-[16px] font-semibold">{{ t('analytics.noData') }}</p>
    <p class="max-w-sm text-body text-[var(--muted)]">{{ t('analytics.noDataHint') }}</p>
  </div>
  <slot v-else />
</template>
