<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import Icon from '@/components/ui/Icon.vue'
import { SOON_FREE_COLOR } from '@/lib/status'
import { useHallStore } from '@/stores/hall'

/** "Next free table in N min" from the forecast (`next_free`). */
const props = withDefaults(defineProps<{ now: number; large?: boolean }>(), { large: false })
const { t } = useI18n()
const hall = useHallStore()

const table = computed(() => (hall.nextFree ? hall.tables[hall.nextFree.table_id] : undefined))
const minutes = computed(() => {
  if (!hall.nextFree) return null
  const ms = Date.parse(hall.nextFree.predicted_free_at) - props.now
  return Number.isFinite(ms) ? Math.max(0, Math.ceil(ms / 60_000)) : null
})
</script>

<template>
  <div
    class="flex items-center gap-3 rounded-[var(--radius-control)] border px-3.5 py-1.5"
    :style="{
      borderColor: hall.nextFree ? SOON_FREE_COLOR : 'var(--line)',
      background: 'var(--surface)',
    }"
    data-testid="hall-next-free"
  >
    <Icon name="clock" :style="{ color: hall.nextFree ? SOON_FREE_COLOR : 'var(--muted)' }" />
    <span class="flex flex-col leading-tight">
      <span class="text-small text-[var(--muted)]">{{ t('hall.nextFree') }}</span>
      <span v-if="hall.nextFree && table" class="font-semibold" :class="large ? 'text-[22px]' : ''">
        {{ table.number }}
        <span v-if="minutes !== null" class="tabular font-normal text-[var(--ink-2)]">
          · {{ t('hall.nextFreeIn', { n: minutes }) }}
        </span>
      </span>
      <span v-else class="text-body text-[var(--muted)]">{{ t('hall.nextFreeNone') }}</span>
    </span>
  </div>
</template>
