<script setup lang="ts">
import { computed, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from '@/components/ui/Button.vue'
import { durationParts } from '@/lib/units'

/** One threshold: label + live value, native range (keyboard friendly), default marker and a per-item reset. */
const props = defineProps<{
  label: string
  hint: string
  min: number
  max: number
  step: number
  def: number
  testid: string
}>()
const model = defineModel<number>({ required: true })
const { t } = useI18n()
const id = useId()

function fmt(sec: number): string {
  const p = durationParts(sec)
  return t(p.unit === 'seconds' ? 'common.seconds' : 'common.minutes', { n: p.n })
}
const defPct = computed(() => ((props.def - props.min) / (props.max - props.min)) * 100)
const pct = computed(() => ((model.value - props.min) / (props.max - props.min)) * 100)
const changed = computed(() => model.value !== props.def)
</script>

<template>
  <div class="flex flex-col gap-2 py-4">
    <div class="flex items-baseline justify-between gap-3">
      <label :for="id" class="font-medium">{{ label }}</label>
      <output class="tabular text-[18px] font-semibold" :for="id" :data-testid="`${testid}-value`">
        {{ fmt(model) }}
      </output>
    </div>
    <p class="text-small text-[var(--muted)]">{{ hint }}</p>
    <div class="relative pt-1.5 pb-5">
      <input
        :id="id"
        v-model.number="model"
        type="range"
        :min="min"
        :max="max"
        :step="step"
        :data-testid="testid"
        class="hv-range w-full"
        :style="{ '--fill': `${pct}%` }"
      />
      <span
        class="pointer-events-none absolute top-0 h-1.5 w-px -translate-x-1/2 bg-[var(--muted)]"
        :style="{ left: `calc(${defPct}% + ${8 - defPct * 0.16}px)` }"
        aria-hidden="true"
      />
      <div class="absolute inset-x-0 bottom-0 flex justify-between text-small text-[var(--muted)]">
        <span class="tabular">{{ fmt(min) }}</span>
        <span class="tabular">{{ fmt(max) }}</span>
      </div>
    </div>
    <div class="flex items-center gap-2 text-small text-[var(--muted)]">
      <span>{{ t('settings.thresholds.default', { value: fmt(def) }) }}</span>
      <Button
        v-if="changed"
        variant="quiet"
        size="sm"
        :data-testid="`${testid}-reset`"
        @click="model = def"
      >
        {{ t('common.reset') }}
      </Button>
    </div>
  </div>
</template>

<style scoped>
.hv-range {
  -webkit-appearance: none;
  appearance: none;
  height: 20px;
  background: transparent;
  cursor: pointer;
}
.hv-range::-webkit-slider-runnable-track {
  height: 6px;
  border-radius: 6px;
  background: linear-gradient(
    to right,
    var(--color-amber) var(--fill),
    var(--line-strong) var(--fill)
  );
}
.hv-range::-moz-range-track {
  height: 6px;
  border-radius: 6px;
  background: var(--line-strong);
}
.hv-range::-moz-range-progress {
  height: 6px;
  border-radius: 6px;
  background: var(--color-amber);
}
.hv-range::-webkit-slider-thumb {
  -webkit-appearance: none;
  width: 20px;
  height: 20px;
  margin-top: -7px;
  border-radius: 50%;
  background: var(--surface);
  border: 2px solid var(--color-amber);
  box-shadow: 0 1px 3px rgba(0, 0, 0, 0.25);
}
.hv-range::-moz-range-thumb {
  width: 16px;
  height: 16px;
  border-radius: 50%;
  background: var(--surface);
  border: 2px solid var(--color-amber);
}
</style>
