<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { WEEK_DAYS, type WeekDay, type WorkingHours } from '@/api/types'

/** One interval per day (the structure allows several; the editor keeps the first and preserves the rest). */
const model = defineModel<WorkingHours>({ required: true })
const { t } = useI18n()

function isOpen(d: WeekDay): boolean {
  return (model.value[d]?.length ?? 0) > 0
}
function toggle(d: WeekDay): void {
  model.value = { ...model.value, [d]: isOpen(d) ? [] : [['10:00', '23:00']] }
}
function setTime(d: WeekDay, idx: 0 | 1, v: string): void {
  const cur = model.value[d]?.[0] ?? ['10:00', '23:00']
  const next: [string, string] = idx === 0 ? [v, cur[1]] : [cur[0], v]
  model.value = { ...model.value, [d]: [next, ...(model.value[d]?.slice(1) ?? [])] }
}
function copyToAll(d: WeekDay): void {
  const src = model.value[d] ?? []
  const next = { ...model.value }
  for (const day of WEEK_DAYS) next[day] = src.map((r) => [r[0], r[1]] as [string, string])
  model.value = next
}
</script>

<template>
  <div
    class="flex flex-col divide-y divide-[var(--line)] rounded-[var(--radius-panel)] border border-[var(--line)]"
    data-testid="working-hours"
  >
    <div v-for="d in WEEK_DAYS" :key="d" class="flex flex-wrap items-center gap-3 px-3 py-2.5">
      <label class="flex w-36 items-center gap-2.5">
        <input
          type="checkbox"
          class="size-4 accent-amber-500"
          :checked="isOpen(d)"
          @change="toggle(d)"
        />
        <span class="font-medium">{{ t(`days.${d}`) }}</span>
      </label>
      <template v-if="isOpen(d)">
        <input
          type="time"
          :value="model[d][0][0]"
          :aria-label="t('venue.opensAt', { day: t(`days.${d}`) })"
          class="h-9 rounded-lg border border-[var(--line-strong)] bg-[var(--surface)] px-2 tabular"
          @change="setTime(d, 0, ($event.target as HTMLInputElement).value)"
        />
        <span class="text-[var(--muted)]" aria-hidden="true">–</span>
        <input
          type="time"
          :value="model[d][0][1]"
          :aria-label="t('venue.closesAt', { day: t(`days.${d}`) })"
          class="h-9 rounded-lg border border-[var(--line-strong)] bg-[var(--surface)] px-2 tabular"
          @change="setTime(d, 1, ($event.target as HTMLInputElement).value)"
        />
        <button
          type="button"
          class="ml-auto text-small text-[var(--muted)] hover:text-[var(--ink)] hover:underline"
          @click="copyToAll(d)"
        >
          {{ t('venue.copyToAll') }}
        </button>
      </template>
      <span v-else class="text-[var(--muted)]">{{ t('venue.dayOff') }}</span>
    </div>
  </div>
</template>
