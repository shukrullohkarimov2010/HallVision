<script setup lang="ts">
import Skeleton from '@/components/ui/Skeleton.vue'

/** A single headline number with its label; `tone` colours only the value when it signals a problem. */
withDefaults(
  defineProps<{
    label: string
    value: string
    hint?: string
    loading?: boolean
    tone?: 'default' | 'danger'
    testid?: string
  }>(),
  { hint: undefined, loading: false, tone: 'default', testid: undefined },
)
</script>

<template>
  <div class="hv-surface flex min-w-0 flex-col gap-1 p-4" :data-testid="testid">
    <p class="truncate text-small text-[var(--muted)]">{{ label }}</p>
    <Skeleton v-if="loading" block height="32px" />
    <p
      v-else
      class="tabular truncate text-[28px] leading-9 font-semibold tracking-[-0.02em]"
      :class="tone === 'danger' ? 'text-status-waiting' : ''"
      :data-testid="testid ? `${testid}-value` : undefined"
    >
      {{ value }}
    </p>
    <p v-if="hint" class="truncate text-small text-[var(--muted)]">{{ hint }}</p>
  </div>
</template>
