<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import LocaleSwitch from '@/components/LocaleSwitch.vue'
import Icon from '@/components/ui/Icon.vue'
import { useAuthStore } from '@/stores/auth'
import { useOrgStore } from '@/stores/org'
import { useUiStore, type Theme } from '@/stores/ui'
import { useVenueStore } from '@/stores/venue'

const { t } = useI18n()
const auth = useAuthStore()
const ui = useUiStore()
const router = useRouter()
const route = useRoute()
const open = ref(false)
const root = ref<HTMLElement | null>(null)

const themes: { value: Theme; icon: string; label: string }[] = [
  { value: 'light', icon: 'sun', label: 'common.themeLight' },
  { value: 'dark', icon: 'moon', label: 'common.themeDark' },
  { value: 'system', icon: 'monitor', label: 'common.themeSystem' },
]

function initials(name: string | undefined): string {
  return (name ?? '?')
    .split(/\s+/)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase() ?? '')
    .join('')
}

function onDoc(e: MouseEvent): void {
  if (open.value && root.value && !root.value.contains(e.target as Node)) open.value = false
}
onMounted(() => document.addEventListener('mousedown', onDoc))
onBeforeUnmount(() => document.removeEventListener('mousedown', onDoc))

async function logout(): Promise<void> {
  open.value = false
  await auth.logout()
  useVenueStore().reset()
  useOrgStore().reset()
  await router.replace(auth.isAuthenticated ? '/' : '/login')
}

function switchOrg(): void {
  open.value = false
  auth.selectOrg(null)
  useVenueStore().reset()
  useOrgStore().reset()
  router.push('/select-org')
}
</script>

<template>
  <div ref="root" class="relative" @keydown.esc="open = false">
    <button
      type="button"
      class="flex items-center gap-2 rounded-full p-0.5 pr-2 hover:bg-[var(--surface-2)]"
      :aria-expanded="open"
      aria-haspopup="menu"
      data-testid="user-menu"
      @click="open = !open"
    >
      <span
        class="grid size-8 place-items-center rounded-full bg-[var(--ink)] text-small font-semibold text-[var(--bg)]"
      >
        {{ initials(auth.user?.name) }}
      </span>
      <Icon name="chevronDown" :size="14" class="text-[var(--muted)]" />
    </button>
    <Transition
      enter-active-class="transition duration-150"
      enter-from-class="opacity-0 -translate-y-1"
      leave-active-class="transition duration-100"
      leave-to-class="opacity-0"
    >
      <div v-if="open" role="menu" class="hv-surface absolute right-0 z-50 mt-2 w-72 p-2">
        <div class="px-3 py-2">
          <p class="truncate font-medium">{{ auth.user?.name }}</p>
          <p class="truncate text-small text-[var(--muted)]">
            {{ auth.user?.email ?? auth.user?.phone }}
          </p>
          <p v-if="auth.currentOrg" class="mt-1 truncate text-small text-[var(--muted)]">
            {{ auth.currentOrg.name }}
          </p>
        </div>
        <div class="my-1 border-t border-[var(--line)]" />
        <div class="flex items-center justify-between px-3 py-2">
          <span class="text-small text-[var(--muted)]">{{ t('common.language') }}</span>
          <LocaleSwitch />
        </div>
        <div class="flex items-center justify-between px-3 py-2">
          <span class="text-small text-[var(--muted)]">{{ t('common.theme') }}</span>
          <div
            role="radiogroup"
            :aria-label="t('common.theme')"
            class="inline-flex rounded-full border border-[var(--line)] p-0.5"
          >
            <button
              v-for="th in themes"
              :key="th.value"
              type="button"
              role="radio"
              :aria-checked="ui.theme === th.value"
              :aria-label="t(th.label)"
              :title="t(th.label)"
              :data-testid="`theme-${th.value}`"
              class="grid size-7 place-items-center rounded-full"
              :class="
                ui.theme === th.value
                  ? 'bg-[var(--ink)] text-[var(--bg)]'
                  : 'text-[var(--muted)] hover:text-[var(--ink)]'
              "
              @click="ui.setTheme(th.value)"
            >
              <Icon :name="th.icon" :size="14" />
            </button>
          </div>
        </div>
        <div class="my-1 border-t border-[var(--line)]" />
        <RouterLink
          :to="route.path.startsWith('/waiter') ? '/waiter/profile' : '/profile'"
          role="menuitem"
          class="menu-item"
          @click="open = false"
        >
          <Icon name="user" :size="16" />{{ t('nav.profile') }}
        </RouterLink>
        <button
          v-if="auth.organizations.length > 1"
          type="button"
          role="menuitem"
          class="menu-item w-full"
          @click="switchOrg"
        >
          <Icon name="building" :size="16" />{{ t('auth.switchOrg') }}
        </button>
        <button
          type="button"
          role="menuitem"
          class="menu-item w-full"
          data-testid="logout"
          @click="logout"
        >
          <Icon name="logout" :size="16" />{{ t('common.logout') }}
        </button>
      </div>
    </Transition>
  </div>
</template>

<style scoped>
.menu-item {
  display: flex;
  align-items: center;
  gap: 10px;
  padding: 8px 12px;
  border-radius: 8px;
  color: var(--ink-2);
  text-align: left;
}
.menu-item:hover {
  background: var(--surface-2);
  color: var(--ink);
}
</style>
