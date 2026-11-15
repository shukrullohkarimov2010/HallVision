<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { useUiStore, type Toast } from '@/stores/ui'
import Icon from './Icon.vue'

const ui = useUiStore()
const { t } = useI18n()

function runAction(toast: Toast): void {
  void toast.action?.run()
  ui.dismiss(toast.id)
}
</script>

<template>
  <div
    class="pointer-events-none fixed inset-x-0 bottom-4 z-[60] flex flex-col items-center gap-2 px-4 sm:right-4 sm:left-auto sm:items-end"
    aria-live="polite"
    aria-atomic="false"
  >
    <TransitionGroup
      enter-active-class="transition duration-200"
      enter-from-class="translate-y-2 opacity-0"
      leave-active-class="transition duration-150"
      leave-to-class="opacity-0"
    >
      <div
        v-for="toast in ui.toasts"
        :key="toast.id"
        role="status"
        data-testid="toast"
        class="pointer-events-auto flex w-full max-w-sm items-start gap-3 rounded-[var(--radius-panel)] border border-[var(--line)] bg-[var(--surface)] px-4 py-3 shadow-xl"
      >
        <span
          class="mt-0.5 grid size-5 shrink-0 place-items-center rounded-full"
          :class="{
            'bg-status-free/15 text-status-free': toast.kind === 'success',
            'bg-red-500/15 text-red-500': toast.kind === 'error',
            'bg-azure/15 text-azure': toast.kind === 'info',
          }"
        >
          <Icon
            :name="toast.kind === 'success' ? 'check' : toast.kind === 'error' ? 'alert' : 'info'"
            :size="13"
          />
        </span>
        <p class="flex-1 text-body">{{ toast.text }}</p>
        <button
          v-if="toast.action"
          type="button"
          class="text-body font-semibold text-amber-600 hover:underline dark:text-amber"
          @click="runAction(toast)"
        >
          {{ toast.action.label }}
        </button>
        <button
          type="button"
          class="text-[var(--muted)] hover:text-[var(--ink)]"
          :aria-label="t('common.close')"
          @click="ui.dismiss(toast.id)"
        >
          <Icon name="x" :size="16" />
        </button>
      </div>
    </TransitionGroup>
  </div>
</template>
