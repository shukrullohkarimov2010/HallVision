<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import Button from './Button.vue'

/** Floating "unsaved changes" bar: appears only when the form is dirty, keeps the primary action in reach. */
defineProps<{ dirty: boolean; saving?: boolean; error?: string | null; testid?: string }>()
const emit = defineEmits<{ save: []; discard: [] }>()
const { t } = useI18n()
</script>

<template>
  <Transition
    enter-active-class="transition duration-200"
    enter-from-class="translate-y-3 opacity-0"
    leave-active-class="transition duration-150"
    leave-to-class="translate-y-3 opacity-0"
  >
    <div
      v-if="dirty"
      class="sticky bottom-4 z-10 mx-auto flex w-full max-w-xl flex-wrap items-center gap-3 rounded-2xl border border-[var(--line-strong)] bg-[var(--surface)] px-4 py-3 shadow-xl"
      role="region"
      :aria-label="t('common.unsaved')"
      :data-testid="testid ?? 'save-bar'"
    >
      <span class="flex-1 text-body font-medium">
        {{ error ?? t('common.unsaved') }}
      </span>
      <Button variant="ghost" size="sm" :disabled="saving" @click="emit('discard')">
        {{ t('common.discard') }}
      </Button>
      <Button
        variant="primary"
        size="sm"
        :loading="saving"
        data-testid="save-bar-save"
        @click="emit('save')"
      >
        {{ t('common.save') }}
      </Button>
    </div>
  </Transition>
</template>
