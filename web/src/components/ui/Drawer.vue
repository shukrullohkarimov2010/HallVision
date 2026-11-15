<script setup lang="ts">
import { ref, toRef, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { useFocusTrap } from '@/composables/useFocusTrap'
import Icon from './Icon.vue'

const props = withDefaults(defineProps<{ open: boolean; title?: string; testid?: string }>(), {
  title: undefined,
  testid: undefined,
})
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const panel = ref<HTMLElement | null>(null)
const titleId = useId()
useFocusTrap(panel, toRef(props, 'open'), () => emit('close'))
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-200"
      enter-from-class="opacity-0"
      leave-active-class="transition duration-150"
      leave-to-class="opacity-0"
    >
      <div v-if="open" class="fixed inset-0 z-40 bg-slate-950/40" @mousedown="emit('close')" />
    </Transition>
    <Transition
      enter-active-class="transition-transform duration-250 ease-out"
      enter-from-class="translate-x-full"
      leave-active-class="transition-transform duration-200 ease-in"
      leave-to-class="translate-x-full"
    >
      <aside
        v-if="open"
        ref="panel"
        role="dialog"
        aria-modal="true"
        :aria-labelledby="titleId"
        :data-testid="testid"
        tabindex="-1"
        class="fixed inset-y-0 right-0 z-50 flex w-full max-w-md flex-col border-l border-[var(--line)] bg-[var(--surface)] shadow-2xl"
      >
        <header class="flex items-center gap-3 border-b border-[var(--line)] px-5 py-4">
          <div :id="titleId" class="flex-1">
            <slot name="title">
              <h2 class="text-title font-semibold">{{ title }}</h2>
            </slot>
          </div>
          <button
            type="button"
            class="rounded-lg p-1.5 text-[var(--muted)] hover:bg-[var(--surface-2)] hover:text-[var(--ink)]"
            :aria-label="t('common.close')"
            @click="emit('close')"
          >
            <Icon name="x" />
          </button>
        </header>
        <div class="flex-1 overflow-y-auto px-5 py-4">
          <slot />
        </div>
      </aside>
    </Transition>
  </Teleport>
</template>
