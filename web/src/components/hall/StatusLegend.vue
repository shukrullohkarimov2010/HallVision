<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { TABLE_STATUSES } from '@/api/types'
import Icon from '@/components/ui/Icon.vue'
import { SOON_FREE_COLOR, STATUS_COLOR, STATUS_ICON, STATUS_INK } from '@/lib/status'

/** Legend of statuses (05 §3.3); icon + text + colour, never colour alone. */
defineProps<{ dark?: boolean; large?: boolean }>()
const { t } = useI18n()
</script>

<template>
  <ul
    class="flex flex-wrap gap-x-5 gap-y-2"
    :class="large ? 'text-body' : 'text-small'"
    :aria-label="t('hall.legend')"
    data-testid="hall-legend"
  >
    <li
      v-for="s in TABLE_STATUSES"
      :key="s"
      class="inline-flex items-center gap-2"
      :class="dark ? 'text-[#b8c2d6]' : 'text-[var(--ink-2)]'"
    >
      <span
        class="grid size-5 place-items-center rounded"
        :class="s === 'unknown' ? 'hv-unknown-hatch' : ''"
        :style="{ background: STATUS_COLOR[s], color: STATUS_INK[s] }"
      >
        <Icon :name="STATUS_ICON[s]" :size="12" />
      </span>
      {{ t(`hall.status.${s}`) }}
    </li>
    <li
      class="inline-flex items-center gap-2"
      :class="dark ? 'text-[#b8c2d6]' : 'text-[var(--ink-2)]'"
    >
      <span
        class="size-5 rounded border-2 border-dashed"
        :style="{ borderColor: SOON_FREE_COLOR }"
        aria-hidden="true"
      />
      {{ t('hall.soonFree') }}
    </li>
  </ul>
</template>
