<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'

const { t } = useI18n()
const route = useRoute()
const title = computed(() => t(String(route.meta.titleKey ?? 'common.soon')))
</script>

<template>
  <section class="p-6">
    <h1 class="text-xl font-semibold" data-testid="page-title">{{ title }}</h1>
    <p class="mt-2 text-slate-500">{{ t('common.soon') }}</p>
  </section>
</template>
