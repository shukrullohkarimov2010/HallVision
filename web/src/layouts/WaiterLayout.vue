<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterView, useRoute, useRouter } from 'vue-router'
import ImpersonationBanner from '@/components/ImpersonationBanner.vue'
import UserMenu from '@/components/UserMenu.vue'
import ConnectionIndicator from '@/components/hall/ConnectionIndicator.vue'
import PushPrompt from '@/components/waiter/PushPrompt.vue'
import Icon from '@/components/ui/Icon.vue'
import { useWaiterRealtime } from '@/composables/useWaiterRealtime'
import { applyUpdate, updateAvailable } from '@/pwa/register'
import { useNotificationsStore } from '@/stores/notifications'
import { useOutboxStore } from '@/stores/outbox'
import { useUiStore } from '@/stores/ui'
import { useVenueStore } from '@/stores/venue'
import { useWaiterStore } from '@/stores/waiter'

/** Mobile shell of the waiter app (05 §3.9): venue and shift in the header, three tabs at the thumb. */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const ui = useUiStore()
const venues = useVenueStore()
const outbox = useOutboxStore()
const notifications = useNotificationsStore()
const waiter = useWaiterStore()

const venueId = computed(() => venues.current?.id ?? 0)
const { reload } = useWaiterRealtime(venueId)

const tabs = computed(() => [
  {
    to: '/waiter',
    icon: 'floor',
    label: t('waiter.tabs.tables'),
    testid: 'waiter-tab-tables',
    exact: false,
  },
  {
    to: '/waiter/notifications',
    icon: 'bell',
    label: t('waiter.notifications'),
    testid: 'waiter-tab-notifications',
    badge: notifications.unreadCount,
  },
  { to: '/waiter/shift', icon: 'clock', label: t('waiter.shift'), testid: 'waiter-tab-shift' },
  { to: '/waiter/profile', icon: 'user', label: t('nav.profile'), testid: 'waiter-tab-profile' },
])
function active(to: string): boolean {
  return to === '/waiter'
    ? route.path === '/waiter' || route.path.startsWith('/waiter/tables')
    : route.path.startsWith(to)
}

let refreshTimer: ReturnType<typeof setInterval> | null = null
onMounted(async () => {
  ui.forceDark = false
  await venues.load()
  void outbox.start()
  void notifications.load()
  // alerts also arrive on the socket; a slow poll covers a dead socket and resolved alerts
  refreshTimer = setInterval(() => void notifications.load(), 30_000)
})
onBeforeUnmount(() => {
  outbox.stop()
  if (refreshTimer) clearInterval(refreshTimer)
})
watch(
  venueId,
  (id) => {
    if (id) void waiter.load(id)
  },
  { immediate: true },
)
// after queued actions were sent, take the real state and alerts again
watch(
  () => outbox.flushedTick,
  () => {
    void reload()
    void notifications.load()
  },
)

const shiftOn = computed(() => waiter.shift !== null)
const offline = computed(() => !outbox.online)

function goto(to: string): void {
  if (route.path !== to) void router.push(to)
}
</script>

<template>
  <div data-testid="layout-waiter" class="flex min-h-dvh flex-col bg-[var(--bg)]">
    <ImpersonationBanner />
    <header class="sticky top-0 z-20 bg-[var(--bg)]/92 pt-[env(safe-area-inset-top)] backdrop-blur">
      <div class="mx-auto flex h-16 w-full max-w-xl items-center gap-3 px-4">
        <div class="min-w-0 flex-1">
          <p
            class="truncate text-[18px] leading-6 font-extrabold tracking-[-0.02em]"
            data-testid="waiter-venue"
          >
            {{ venues.current?.name ?? 'HallVision' }}
          </p>
          <p
            class="flex items-center gap-1.5 text-small"
            :class="shiftOn ? 'text-status-free' : 'text-[var(--muted)]'"
            data-testid="waiter-shift-status"
            :data-on="shiftOn"
          >
            <span
              class="size-2 rounded-full"
              :class="shiftOn ? 'bg-status-free' : 'bg-[var(--line-strong)]'"
              aria-hidden="true"
            />
            {{ shiftOn ? t('waiter.shiftOn') : t('waiter.shiftOff') }}
          </p>
        </div>
        <ConnectionIndicator />
        <UserMenu />
      </div>
      <div
        v-if="offline || outbox.count"
        role="status"
        class="bg-brand px-4 py-2 text-center text-body font-medium text-on-brand"
        data-testid="waiter-offline-banner"
      >
        <Icon name="wifiOff" :size="15" class="mr-1.5 inline align-[-3px]" />
        {{ offline ? t('waiter.offline') : t('waiter.sending') }}
        <template v-if="outbox.count">
          · {{ t('waiter.pendingCount', { n: outbox.count }) }}</template
        >
      </div>
      <div
        v-if="updateAvailable"
        role="status"
        class="flex items-center justify-center gap-3 bg-[var(--ink)] px-4 py-2 text-body text-[var(--bg)]"
        data-testid="pwa-update"
      >
        {{ t('waiter.update') }}
        <button
          type="button"
          class="rounded-md bg-brand px-3 py-1 font-semibold text-on-brand"
          data-testid="pwa-update-apply"
          @click="applyUpdate"
        >
          {{ t('waiter.updateApply') }}
        </button>
      </div>
    </header>

    <main
      id="main"
      class="mx-auto w-full max-w-xl flex-1 px-4 pt-4 pb-[calc(96px+env(safe-area-inset-bottom))]"
      tabindex="-1"
    >
      <RouterView />
    </main>

    <nav
      class="fixed inset-x-0 bottom-0 z-30 border-t border-[var(--line)] bg-[var(--surface)]/95 pb-[env(safe-area-inset-bottom)] backdrop-blur"
      :aria-label="t('common.menu')"
    >
      <div class="mx-auto grid max-w-xl grid-cols-4">
        <button
          v-for="tab in tabs"
          :key="tab.to"
          type="button"
          class="relative flex h-[72px] min-w-0 flex-col items-center justify-center gap-0.5 px-1 text-center text-[11px] font-semibold transition-colors"
          :class="active(tab.to) ? 'text-[var(--ink)]' : 'text-[var(--muted)]'"
          :aria-current="active(tab.to) ? 'page' : undefined"
          :data-testid="tab.testid"
          @click="goto(tab.to)"
        >
          <span
            class="relative rounded-full px-5 py-1 transition-colors"
            :class="active(tab.to) ? 'bg-brand-soft text-brand-strong dark:text-brand' : ''"
          >
            <Icon :name="tab.icon" :size="24" />
            <span
              v-if="tab.badge"
              class="tabular absolute -top-1.5 -right-3 grid min-w-5 place-items-center rounded-full bg-status-waiting px-1 text-[11px] leading-5 font-semibold text-white"
              data-testid="waiter-unread-badge"
              >{{ tab.badge }}</span
            >
          </span>
          <span class="w-full truncate">{{ tab.label }}</span>
        </button>
      </div>
    </nav>
    <PushPrompt />
  </div>
</template>

<style scoped>
a {
  -webkit-tap-highlight-color: transparent;
}
</style>
