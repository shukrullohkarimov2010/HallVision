<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { TableStatus } from '@/api/types'
import Icon from '@/components/ui/Icon.vue'
import { STATUS_COLOR, STATUS_ICON, STATUS_INK } from '@/lib/status'

/** Status is never colour alone (05 §8): fill + icon + text. */
withDefaults(defineProps<{ status: TableStatus; size?: 'sm' | 'md' | 'lg'; solid?: boolean }>(), {
  size: 'md',
  solid: true,
})
const { t } = useI18n()
</script>

<template>
  <span
    class="inline-flex items-center gap-1.5 rounded-full font-medium whitespace-nowrap"
    :class="[
      size === 'sm'
        ? 'px-2 py-0.5 text-small'
        : size === 'lg'
          ? 'px-3.5 py-1.5 text-[15px]'
          : 'px-2.5 py-1 text-body',
      status === 'waiting' ? 'animate-pulse-wait' : '',
      status === 'unknown' ? 'hv-unknown-hatch' : '',
    ]"
    :style="
      solid
        ? { background: STATUS_COLOR[status], color: STATUS_INK[status] }
        : { color: STATUS_COLOR[status], boxShadow: `inset 0 0 0 1.5px ${STATUS_COLOR[status]}` }
    "
    :data-status="status"
  >
    <Icon :name="STATUS_ICON[status]" :size="size === 'lg' ? 18 : 14" />
    {{ t(`hall.status.${status}`) }}
  </span>
</template>
