<script setup lang="ts">
import { ref, toRef, useId } from 'vue'
import { useI18n } from 'vue-i18n'
import { useFocusTrap } from '@/composables/useFocusTrap'
import Icon from './Icon.vue'

const props = withDefaults(
  defineProps<{
    open: boolean
    title?: string
    size?: 'sm' | 'md' | 'lg' | 'xl'
    testid?: string
    dismissable?: boolean
  }>(),
  { title: undefined, size: 'md', testid: undefined, dismissable: true },
)
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const panel = ref<HTMLElement | null>(null)
const titleId = useId()

function close(): void {
  if (props.dismissable) emit('close')
}
useFocusTrap(panel, toRef(props, 'open'), close)
</script>

<template>
  <Teleport to="body">
    <Transition
      enter-active-class="transition duration-200"
      enter-from-class="opacity-0"
      leave-active-class="transition duration-150"
      leave-to-class="opacity-0"
    >
      <div
        v-if="open"
        class="fixed inset-0 z-50 flex items-end justify-center bg-[#07110e]/60 p-0 backdrop-blur-[3px] sm:items-center sm:p-6"
        @mousedown.self="close"
      >
        <div
          ref="panel"
          role="dialog"
          aria-modal="true"
          :aria-labelledby="title ? titleId : undefined"
          :data-testid="testid"
          tabindex="-1"
          class="hv-surface hv-pop hv-safe-bottom flex max-h-[92vh] w-full animate-rise flex-col overflow-hidden rounded-t-[26px] rounded-b-none sm:rounded-[var(--radius-panel)]"
          :class="{
            'sm:max-w-sm': size === 'sm',
            'sm:max-w-lg': size === 'md',
            'sm:max-w-2xl': size === 'lg',
            'sm:max-w-4xl': size === 'xl',
          }"
        >
          <header v-if="title || dismissable" class="flex items-start gap-3 px-6 pt-6 pb-3">
            <h2 v-if="title" :id="titleId" class="hv-title flex-1">{{ title }}</h2>
            <span v-else class="flex-1" />
            <button
              v-if="dismissable"
              type="button"
              class="-m-1 rounded-lg p-1.5 text-[var(--muted)] hover:bg-[var(--surface-2)] hover:text-[var(--ink)]"
              :aria-label="t('common.close')"
              @click="close"
            >
              <Icon name="x" />
            </button>
          </header>
          <div class="overflow-y-auto px-6 pb-6">
            <slot />
          </div>
          <footer
            v-if="$slots.footer"
            class="flex flex-wrap justify-end gap-2 border-t border-[var(--line)] bg-[var(--surface-2)]/60 px-6 py-4"
          >
            <slot name="footer" />
          </footer>
        </div>
      </div>
    </Transition>
  </Teleport>
</template>
