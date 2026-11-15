<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import Button from './Button.vue'
import Modal from './Modal.vue'

withDefaults(
  defineProps<{
    open: boolean
    title: string
    text?: string
    confirmLabel?: string
    danger?: boolean
    loading?: boolean
    testid?: string
    confirmDisabled?: boolean
  }>(),
  {
    text: undefined,
    confirmLabel: undefined,
    danger: false,
    loading: false,
    testid: 'confirm-dialog',
    confirmDisabled: false,
  },
)
const emit = defineEmits<{ confirm: []; cancel: [] }>()
const { t } = useI18n()
</script>

<template>
  <Modal :open="open" :title="title" size="sm" :testid="testid" @close="emit('cancel')">
    <p v-if="text" class="text-body text-[var(--ink-2)]">{{ text }}</p>
    <slot />
    <template #footer>
      <Button variant="ghost" @click="emit('cancel')">{{ t('common.cancel') }}</Button>
      <Button
        :variant="danger ? 'danger' : 'primary'"
        :loading="loading"
        :disabled="confirmDisabled"
        data-testid="confirm-ok"
        @click="emit('confirm')"
      >
        {{ confirmLabel ?? t('common.confirm') }}
      </Button>
    </template>
  </Modal>
</template>
