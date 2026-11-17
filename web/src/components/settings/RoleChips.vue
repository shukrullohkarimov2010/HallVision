<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import type { Role } from '@/api/types'

/** Multi-select of roles as toggle chips (aria-pressed), used by notification rules. */
const props = defineProps<{ options: Role[]; label: string; testid?: string }>()
const model = defineModel<Role[]>({ required: true })
const { t } = useI18n()

function toggle(r: Role): void {
  model.value = model.value.includes(r)
    ? model.value.filter((x) => x !== r)
    : props.options.filter((o) => o === r || model.value.includes(o))
}
</script>

<template>
  <fieldset class="flex flex-col gap-1.5" :data-testid="testid">
    <legend class="mb-1.5 text-small font-medium text-[var(--ink-2)]">{{ label }}</legend>
    <div class="flex flex-wrap gap-2">
      <button
        v-for="r in options"
        :key="r"
        type="button"
        :aria-pressed="model.includes(r)"
        :data-testid="testid ? `${testid}-${r}` : undefined"
        class="h-9 rounded-full border px-3.5 text-body font-medium transition-colors"
        :class="
          model.includes(r)
            ? 'border-brand bg-brand/15 text-[var(--ink)]'
            : 'border-[var(--line-strong)] text-[var(--muted)] hover:text-[var(--ink)]'
        "
        @click="toggle(r)"
      >
        {{ t(`team.roles.${r}`) }}
      </button>
    </div>
  </fieldset>
</template>
