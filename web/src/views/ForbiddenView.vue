<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import Icon from '@/components/ui/Icon.vue'

const { t } = useI18n()
</script>

<template>
  <section
    data-testid="forbidden"
    class="mx-auto flex max-w-md flex-col items-center py-20 text-center"
  >
    <span
      class="grid size-14 place-items-center rounded-2xl bg-[var(--surface-2)] text-[var(--muted)]"
      ><Icon name="lock" :size="26"
    /></span>
    <p
      class="mt-5 text-[44px] leading-none font-semibold tracking-[-0.04em] text-[var(--muted)] tabular"
    >
      403
    </p>
    <h2 class="mt-3 text-title font-semibold">{{ t('common.forbidden') }}</h2>
    <p class="mt-2 text-[var(--muted)]">{{ t('common.forbiddenText') }}</p>
    <RouterLink to="/" class="mt-6 font-medium underline-offset-4 hover:underline">{{
      t('common.toHome')
    }}</RouterLink>
  </section>
</template>
