<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { RouterLink, RouterView, useRoute } from 'vue-router'
import BrandMark from '@/components/BrandMark.vue'
import UserMenu from '@/components/UserMenu.vue'

const { t } = useI18n()
const route = useRoute()
const tabs = [
  { to: '/admin/organizations', label: 'admin.organizations', testid: 'admin-tab-orgs' },
  { to: '/admin/devices', label: 'admin.devices', testid: 'admin-tab-devices' },
  { to: '/admin/stats', label: 'admin.stats', testid: 'admin-tab-stats' },
]
</script>

<template>
  <div data-testid="layout-admin" class="min-h-dvh bg-[var(--bg)]">
    <header class="sticky top-0 z-20 border-b border-[var(--line)] bg-[var(--bg)]/90 backdrop-blur">
      <div class="mx-auto flex h-16 max-w-7xl items-center gap-4 px-4 sm:px-6">
        <RouterLink to="/" class="rounded-lg"><BrandMark /></RouterLink>
        <span
          class="rounded-full bg-[var(--ink)] px-2.5 py-0.5 text-small font-medium text-[var(--bg)]"
          >{{ t('nav.admin') }}</span
        >
        <div class="ml-auto"><UserMenu /></div>
      </div>
      <nav
        class="mx-auto flex max-w-7xl gap-1 overflow-x-auto px-4 sm:px-6"
        :aria-label="t('nav.admin')"
      >
        <RouterLink
          v-for="tab in tabs"
          :key="tab.to"
          :to="tab.to"
          :data-testid="tab.testid"
          class="-mb-px border-b-2 px-3 py-2.5 text-body font-medium"
          :class="
            route.path.startsWith(tab.to)
              ? 'border-amber text-[var(--ink)]'
              : 'border-transparent text-[var(--muted)] hover:text-[var(--ink)]'
          "
        >
          {{ t(tab.label) }}
        </RouterLink>
      </nav>
    </header>
    <main id="main" class="mx-auto max-w-7xl px-4 py-6 sm:px-6">
      <RouterView />
    </main>
  </div>
</template>
