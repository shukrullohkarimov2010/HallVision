<script setup lang="ts">
import { computed } from 'vue'
import type { TableStatus } from '@/api/types'
import { STATUS_COLOR, STATUS_INK, statusSolid, statusTint } from '@/lib/status'

/**
 * The table plate: the numbered plaque of a table stand, filled with the status colour. It is the one
 * signature element of the product, so a column of tables reads like a row of plaques on a pass.
 * Status is never colour alone (05 section 8): the badge next to it carries the icon and the word.
 */
const props = withDefaults(
  defineProps<{ number: string; status: TableStatus; size?: 'sm' | 'md' | 'lg' }>(),
  { size: 'md' },
)
const long = computed(() => props.number.length > 3)
</script>

<template>
  <span
    class="tabular relative grid shrink-0 place-items-center rounded-[14px] leading-none font-extrabold tracking-[-0.03em]"
    :class="[
      size === 'sm'
        ? 'size-11 text-[18px]'
        : size === 'lg'
          ? 'size-[76px] text-[34px]'
          : 'size-14 text-[26px]',
      long ? 'text-[0.78em]' : '',
      status === 'waiting' ? 'animate-ring' : '',
      status === 'unknown' ? 'hv-unknown-hatch' : '',
    ]"
    :style="
      statusSolid(status)
        ? { background: STATUS_COLOR[status], color: STATUS_INK[status] }
        : {
            background: statusTint(status),
            color: 'var(--ink)',
            boxShadow: `inset 0 0 0 2.5px ${STATUS_COLOR[status]}`,
          }
    "
    :data-status="status"
    aria-hidden="true"
  >
    {{ number }}
  </span>
</template>
