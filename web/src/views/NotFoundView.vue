<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import BrandMark from '@/components/BrandMark.vue'

const { t } = useI18n()
</script>

<template>
  <main
    data-testid="not-found"
    class="mx-auto flex min-h-dvh max-w-md flex-col items-center justify-center px-6 text-center"
  >
    <BrandMark :size="36" :wordmark="false" />
    <p
      class="mt-6 text-[44px] leading-none font-semibold tracking-[-0.04em] text-[var(--muted)] tabular"
    >
      404
    </p>
    <h1 class="mt-3 text-title font-semibold">{{ t('common.notFound') }}</h1>
    <p class="mt-2 text-[var(--muted)]">{{ t('common.notFoundText') }}</p>
    <RouterLink to="/" class="mt-6 font-medium underline-offset-4 hover:underline">{{
      t('common.toHome')
    }}</RouterLink>
  </main>
</template>
