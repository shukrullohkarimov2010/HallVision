<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import Button from './Button.vue'
import Icon from './Icon.vue'

withDefaults(defineProps<{ title?: string; text?: string; compact?: boolean }>(), {
  title: undefined,
  text: undefined,
  compact: false,
})
const emit = defineEmits<{ retry: [] }>()
const { t } = useI18n()
</script>

<template>
  <div
    role="alert"
    data-testid="error-state"
    class="flex items-center gap-3 rounded-[var(--radius-panel)] border border-red-500/30 bg-red-500/[0.06] px-4 py-3"
    :class="compact ? '' : 'my-4'"
  >
    <Icon name="alert" class="text-red-500" />
    <div class="flex-1">
      <p class="font-medium">{{ title ?? t('common.error') }}</p>
      <p class="text-small text-[var(--muted)]">{{ text ?? t('common.errorText') }}</p>
    </div>
    <Button size="sm" icon="refresh" @click="emit('retry')">{{ t('common.retry') }}</Button>
  </div>
</template>
