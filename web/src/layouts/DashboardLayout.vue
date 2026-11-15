<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, RouterView, useRoute, useRouter } from 'vue-router'
import BrandMark from '@/components/BrandMark.vue'
import ImpersonationBanner from '@/components/ImpersonationBanner.vue'
import PlanUpsellScreen from '@/components/PlanUpsellScreen.vue'
import UserMenu from '@/components/UserMenu.vue'
import VenueSwitcher from '@/components/VenueSwitcher.vue'
import Icon from '@/components/ui/Icon.vue'
import type { Ability } from '@/lib/permissions'
import { useAuthStore } from '@/stores/auth'
import { useOrgStore } from '@/stores/org'
import { useUiStore } from '@/stores/ui'
import { useVenueStore } from '@/stores/venue'

const { t } = useI18n()
const auth = useAuthStore()
const org = useOrgStore()
const ui = useUiStore()
const venues = useVenueStore()
const route = useRoute()
const router = useRouter()
const mobileOpen = ref(false)

interface NavItem {
  to: string
  label: string
  icon: string
  ability: Ability
  testid: string
  match?: string
}

onMounted(() => {
  ui.forceDark = false
  if (auth.orgId) void venues.load()
})
watch(
  () => auth.orgId,
  (id) => id && venues.load(true),
)
watch(
  () => route.fullPath,
  () => (mobileOpen.value = false),
)

const vid = computed(() => venues.current?.id ?? null)

const venueNav = computed<NavItem[]>(() => {
  const id = vid.value
  if (!id) return []
  const items: NavItem[] = [
    {
      to: `/venues/${id}/hall`,
      label: t('nav.hall'),
      icon: 'floor',
      ability: 'hall.view',
      testid: 'nav-hall',
    },
    {
      to: `/venues/${id}/analytics/occupancy`,
      match: `/venues/${id}/analytics`,
      label: t('nav.analytics'),
      icon: 'chart',
      ability: 'analytics.light',
      testid: 'nav-analytics',
    },
    {
      to: `/venues/${id}/events`,
      label: t('nav.events'),
      icon: 'events',
      ability: 'events.view',
      testid: 'nav-events',
    },
    {
      to: `/venues/${id}/setup`,
      label: t('nav.setup'),
      icon: 'setup',
      ability: 'setup.access',
      testid: 'nav-setup',
    },
    {
      to: `/venues/${id}/settings`,
      label: t('nav.settings'),
      icon: 'settings',
      ability: 'venue.settings',
      testid: 'nav-settings',
    },
    {
      to: `/venues/${id}/team`,
      label: t('nav.team'),
      icon: 'team',
      ability: 'team.manage',
      testid: 'nav-team',
    },
  ]
  return items.filter((i) => auth.can(i.ability, id))
})

const companyNav = computed<NavItem[]>(() =>
  (
    [
      {
        to: '/organization',
        label: t('nav.organization'),
        icon: 'building',
        ability: 'organization.view',
        testid: 'nav-organization',
      },
      {
        to: '/ai-reports',
        label: t('nav.aiReports'),
        icon: 'sparkles',
        ability: 'ai_reports.view',
        testid: 'nav-ai-reports',
      },
      {
        to: '/audit',
        label: t('nav.audit'),
        icon: 'shield',
        ability: 'audit.view',
        testid: 'nav-audit',
      },
      { to: '/admin', label: t('nav.admin'), icon: 'cpu', ability: 'admin', testid: 'nav-admin' },
    ] satisfies NavItem[]
  ).filter((i) => auth.can(i.ability)),
)

const showOverview = computed(() => auth.can('dashboard.view'))
const showWaiter = computed(() => auth.roles.includes('waiter') || auth.roles.includes('host'))
const missingFeature = computed(() => {
  const f = route.meta.feature
  return f && !org.feature(f) ? f : null
})

function isActive(item: NavItem): boolean {
  return route.path.startsWith(item.match ?? item.to)
}

function openHallScreen(): void {
  if (vid.value) router.push(`/hall/${vid.value}`)
}
</script>

<template>
  <div data-testid="layout-dashboard" class="min-h-dvh bg-[var(--bg)]">
    <a
      href="#main"
      class="sr-only z-[70] rounded-lg bg-[var(--surface)] px-3 py-2 focus:not-sr-only focus:fixed focus:top-2 focus:left-2"
    >
      {{ t('common.skipToContent') }}
    </a>
    <ImpersonationBanner />

    <!-- Mobile scrim -->
    <div
      v-if="mobileOpen"
      class="fixed inset-0 z-30 bg-slate-950/50 lg:hidden"
      @click="mobileOpen = false"
    />

    <aside
      class="fixed inset-y-0 left-0 z-40 flex flex-col border-r border-[var(--line)] bg-[var(--surface)] transition-[width,transform] duration-200 lg:translate-x-0"
      :class="[
        ui.sidebarCollapsed ? 'lg:w-[72px]' : 'lg:w-[248px]',
        mobileOpen ? 'w-[264px] translate-x-0' : 'w-[264px] -translate-x-full',
      ]"
      :aria-label="t('common.menu')"
    >
      <div class="flex h-16 items-center gap-2 px-4">
        <RouterLink to="/" class="rounded-lg">
          <BrandMark :wordmark="!ui.sidebarCollapsed || mobileOpen" />
        </RouterLink>
      </div>

      <div v-if="!ui.sidebarCollapsed || mobileOpen" class="px-3 pb-2">
        <VenueSwitcher />
      </div>

      <nav class="flex-1 overflow-y-auto px-3 pb-4">
        <RouterLink
          v-if="showOverview"
          to="/dashboard"
          data-testid="nav-dashboard"
          class="nav-item"
          :class="route.path === '/dashboard' ? 'nav-active' : ''"
          :title="ui.sidebarCollapsed ? t('nav.dashboard') : undefined"
        >
          <Icon name="overview" />
          <span v-if="!ui.sidebarCollapsed || mobileOpen">{{ t('nav.dashboard') }}</span>
        </RouterLink>

        <template v-if="venueNav.length">
          <p
            v-if="!ui.sidebarCollapsed || mobileOpen"
            class="mt-5 mb-1.5 px-3 text-small text-[var(--muted)]"
          >
            {{ venues.current?.name ?? t('nav.sectionVenue') }}
          </p>
          <div v-else class="my-3 border-t border-[var(--line)]" />
          <RouterLink
            v-for="item in venueNav"
            :key="item.to"
            :to="item.to"
            :data-testid="item.testid"
            class="nav-item"
            :class="isActive(item) ? 'nav-active' : ''"
            :title="ui.sidebarCollapsed ? item.label : undefined"
            :aria-current="isActive(item) ? 'page' : undefined"
          >
            <Icon :name="item.icon" />
            <span v-if="!ui.sidebarCollapsed || mobileOpen">{{ item.label }}</span>
          </RouterLink>
          <button
            v-if="vid && auth.can('hallscreen.view', vid)"
            type="button"
            class="nav-item w-full"
            data-testid="nav-hall-screen"
            :title="ui.sidebarCollapsed ? t('nav.hallScreen') : undefined"
            @click="openHallScreen"
          >
            <Icon name="monitor" />
            <span v-if="!ui.sidebarCollapsed || mobileOpen">{{ t('nav.hallScreen') }}</span>
          </button>
        </template>

        <template v-if="companyNav.length || showWaiter">
          <p
            v-if="!ui.sidebarCollapsed || mobileOpen"
            class="mt-5 mb-1.5 px-3 text-small text-[var(--muted)]"
          >
            {{ t('nav.sectionCompany') }}
          </p>
          <div v-else class="my-3 border-t border-[var(--line)]" />
          <RouterLink
            v-for="item in companyNav"
            :key="item.to"
            :to="item.to"
            :data-testid="item.testid"
            class="nav-item"
            :class="isActive(item) ? 'nav-active' : ''"
            :title="ui.sidebarCollapsed ? item.label : undefined"
          >
            <Icon :name="item.icon" />
            <span v-if="!ui.sidebarCollapsed || mobileOpen">{{ item.label }}</span>
          </RouterLink>
          <RouterLink
            v-if="showWaiter"
            to="/waiter"
            class="nav-item"
            data-testid="nav-waiter"
            :title="ui.sidebarCollapsed ? t('nav.waiter') : undefined"
          >
            <Icon name="bell" />
            <span v-if="!ui.sidebarCollapsed || mobileOpen">{{ t('nav.waiter') }}</span>
          </RouterLink>
        </template>
      </nav>

      <button
        type="button"
        class="hidden h-11 items-center gap-3 border-t border-[var(--line)] px-6 text-small text-[var(--muted)] hover:text-[var(--ink)] lg:flex"
        :aria-label="ui.sidebarCollapsed ? t('nav.expand') : t('nav.collapse')"
        @click="ui.toggleSidebar()"
      >
        <Icon :name="ui.sidebarCollapsed ? 'chevronRight' : 'chevronLeft'" :size="16" />
        <span v-if="!ui.sidebarCollapsed">{{ t('nav.collapse') }}</span>
      </button>
    </aside>

    <div
      class="flex min-h-dvh flex-col transition-[padding] duration-200"
      :class="ui.sidebarCollapsed ? 'lg:pl-[72px]' : 'lg:pl-[248px]'"
    >
      <header
        class="sticky top-0 z-20 flex h-16 items-center gap-3 border-b border-[var(--line)] bg-[var(--bg)]/85 px-4 backdrop-blur sm:px-6"
      >
        <button
          type="button"
          class="-ml-1 rounded-lg p-2 text-[var(--ink-2)] hover:bg-[var(--surface-2)] lg:hidden"
          :aria-label="t('common.menu')"
          :aria-expanded="mobileOpen"
          data-testid="nav-toggle"
          @click="mobileOpen = !mobileOpen"
        >
          <Icon name="menu" />
        </button>
        <h1 class="truncate text-[16px] font-semibold" data-testid="page-title">
          {{ route.meta.titleKey ? t(route.meta.titleKey) : undefined }}
        </h1>
        <div id="header-slot" class="ml-auto flex items-center gap-2" />
        <UserMenu />
      </header>

      <main id="main" class="flex-1 px-4 py-5 sm:px-6 lg:px-8 lg:py-7" tabindex="-1">
        <PlanUpsellScreen v-if="missingFeature" :feature="missingFeature" />
        <RouterView v-else v-slot="{ Component }">
          <component :is="Component" :key="route.path" />
        </RouterView>
      </main>
    </div>
  </div>
</template>

<style scoped>
.nav-item {
  display: flex;
  align-items: center;
  gap: 12px;
  height: 40px;
  padding: 0 12px;
  margin-top: 2px;
  border-radius: 10px;
  color: var(--ink-2);
  font-weight: 500;
  white-space: nowrap;
  overflow: hidden;
  position: relative;
}
.nav-item:hover {
  background: var(--surface-2);
  color: var(--ink);
}
.nav-active {
  background: var(--surface-2);
  color: var(--ink);
}
.nav-active::before {
  content: '';
  position: absolute;
  left: 0;
  top: 9px;
  bottom: 9px;
  width: 3px;
  border-radius: 3px;
  background: var(--color-amber);
}
</style>
