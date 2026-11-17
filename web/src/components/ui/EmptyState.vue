<script setup lang="ts">
import Icon from './Icon.vue'

withDefaults(defineProps<{ title: string; text?: string; icon?: string; testid?: string }>(), {
  text: undefined,
  icon: 'floor',
  testid: 'empty-state',
})
</script>

<template>
  <div class="flex flex-col items-center gap-3 px-6 py-12 text-center" :data-testid="testid">
    <div class="relative grid size-16 place-items-center rounded-[20px] bg-brand-soft text-brand">
      <Icon :name="icon" :size="28" />
    </div>
    <h3 class="text-[17px] font-bold tracking-[-0.01em]">{{ title }}</h3>
    <p v-if="text" class="max-w-sm text-body text-[var(--muted)]">{{ text }}</p>
    <div v-if="$slots.default" class="mt-2 flex flex-wrap justify-center gap-2"><slot /></div>
  </div>
</template>
