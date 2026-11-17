<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { TABLE_STATUSES, type TableStatus } from '@/api/types'
import Icon from '@/components/ui/Icon.vue'
import { STATUS_COLOR, STATUS_ICON, STATUS_INK } from '@/lib/status'
import { useHallStore } from '@/stores/hall'
import NextFreeCard from './NextFreeCard.vue'

/** Counters per status, the queue and the next free table (05 §3.3). */
const props = withDefaults(defineProps<{ now: number; large?: boolean; hideEmpty?: boolean }>(), {
  large: false,
  hideEmpty: false,
})
const emit = defineEmits<{ filter: [status: TableStatus] }>()
const { t } = useI18n()
const hall = useHallStore()
const shown = computed(() =>
  TABLE_STATUSES.filter((s) => !props.hideEmpty || hall.counts[s] > 0 || s === 'waiting'),
)
</script>

<template>
  <section
    class="flex flex-wrap items-stretch gap-3"
    :aria-label="t('hall.legend')"
    data-testid="hall-summary"
  >
    <ul class="flex flex-wrap gap-2">
      <li v-for="s in shown" :key="s">
        <button
          type="button"
          class="flex items-center gap-2.5 rounded-[18px] border border-[var(--line)] bg-[var(--surface)] py-1.5 pr-4 pl-1.5 transition-colors hover:border-[var(--ink-2)]"
          :class="large ? 'gap-3 py-2 pr-4 pl-2' : ''"
          :data-testid="`summary-${s}`"
          @click="emit('filter', s)"
        >
          <span
            class="grid place-items-center rounded-[13px]"
            :class="large ? 'size-9' : 'size-7'"
            :style="{ background: STATUS_COLOR[s], color: STATUS_INK[s] }"
          >
            <Icon :name="STATUS_ICON[s]" :size="large ? 20 : 16" />
          </span>
          <span class="flex flex-col items-start leading-tight">
            <span
              class="tabular font-extrabold tracking-[-0.02em]"
              :class="large ? 'text-[30px] leading-8' : 'text-[20px]'"
            >
              {{ hall.counts[s] }}
            </span>
            <span class="text-[var(--muted)]" :class="large ? 'text-body' : 'text-small'">
              {{ t(`hall.status.${s}`) }}
            </span>
          </span>
        </button>
      </li>
    </ul>

    <div
      class="flex items-center gap-3 rounded-[var(--radius-control)] border border-[var(--line)] bg-[var(--surface)] px-3.5 py-1.5"
      data-testid="hall-queue"
    >
      <Icon name="users" class="text-[var(--muted)]" />
      <span class="flex flex-col leading-tight">
        <span class="font-semibold" :class="large ? 'text-[22px]' : ''">
          {{ t('hall.queue')
          }}<template v-if="hall.queue">
            · <span class="tabular">{{ hall.queue.length }}</span></template
          >
        </span>
        <span class="text-small text-[var(--muted)]">
          <template v-if="hall.queue && hall.queue.length && hall.queue.est_wait_min != null">
            {{ t('hall.queueWait', { n: hall.queue.est_wait_min }) }}
          </template>
          <template v-else>{{ t('hall.queueNone') }}</template>
        </span>
      </span>
    </div>

    <NextFreeCard :now="now" :large="large" />
  </section>
</template>
