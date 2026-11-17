<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import type { TableStatus } from '@/api/types'
import BrandMark from '@/components/BrandMark.vue'
import LocaleSwitch from '@/components/LocaleSwitch.vue'
import StatusBadge from '@/components/hall/StatusBadge.vue'
import TablePlate from '@/components/hall/TablePlate.vue'
import Icon from '@/components/ui/Icon.vue'
import WelcomeHallDemo from '@/components/welcome/WelcomeHallDemo.vue'
import { useAuthStore } from '@/stores/auth'

/**
 * Public first page (before sign-up): what the product is, in the order a restaurant owner asks it:
 * what will I see, how does it get there, who uses it, what happens to my video, how do I start.
 */
const { t } = useI18n()
const auth = useAuthStore()

const statuses: { status: TableStatus; number: string }[] = [
  { status: 'free', number: '01' },
  { status: 'seated', number: '02' },
  { status: 'waiting', number: '03' },
  { status: 'serving', number: '04' },
  { status: 'cleaning', number: '05' },
  { status: 'reserved', number: '06' },
  { status: 'unknown', number: '07' },
]
const steps = [1, 2, 3] as const
const privacy = [
  { key: 'privacyP1', icon: 'shield' },
  { key: 'privacyP2', icon: 'eye' },
  { key: 'privacyP3', icon: 'video' },
] as const
// hourly load of a typical day, the shape the owner sees in the analytics
const bars = [8, 10, 18, 42, 78, 92, 70, 44, 38, 60, 88, 95, 74, 40, 16]

const primaryLink =
  'inline-flex h-13 items-center justify-center rounded-[var(--radius-control)] bg-brand px-7 text-[16px] font-semibold text-on-brand transition-colors hover:bg-brand-strong'
const secondaryLink =
  'inline-flex h-13 items-center justify-center rounded-[var(--radius-control)] border border-[var(--line-strong)] bg-[var(--surface)] px-7 text-[16px] font-semibold text-[var(--ink)] transition-colors hover:border-[var(--ink-2)]'
</script>

<template>
  <div data-testid="welcome" class="min-h-dvh bg-[var(--bg)] text-[var(--ink)]">
    <a
      href="#main"
      class="sr-only z-[70] rounded-lg bg-[var(--surface)] px-3 py-2 focus:not-sr-only focus:fixed focus:top-2 focus:left-2"
    >
      {{ t('common.skipToContent') }}
    </a>

    <header class="mx-auto flex max-w-6xl items-center gap-3 px-5 py-5 sm:px-8">
      <RouterLink to="/welcome" class="rounded-lg">
        <span class="hidden sm:block"><BrandMark /></span>
        <span class="sm:hidden"><BrandMark :wordmark="false" /></span>
      </RouterLink>
      <nav
        class="ml-8 hidden items-center gap-6 text-body font-semibold text-[var(--ink-2)] md:flex"
      >
        <a href="#how" class="hover:text-[var(--ink)]">{{ t('welcome.navHow') }}</a>
        <a href="#who" class="hover:text-[var(--ink)]">{{ t('welcome.navWho') }}</a>
        <a href="#privacy" class="hover:text-[var(--ink)]">{{ t('welcome.navPrivacy') }}</a>
      </nav>
      <div class="ml-auto flex items-center gap-2 sm:gap-3">
        <LocaleSwitch />
        <RouterLink
          v-if="auth.isAuthenticated"
          to="/"
          class="inline-flex h-10 items-center rounded-[var(--radius-control)] bg-brand px-4 font-semibold text-on-brand hover:bg-brand-strong"
          data-testid="welcome-open-app"
        >
          {{ t('welcome.openApp') }}
        </RouterLink>
        <template v-else>
          <RouterLink
            to="/login"
            class="hidden h-10 items-center rounded-[var(--radius-control)] px-4 font-semibold text-[var(--ink-2)] hover:bg-[var(--surface-2)] sm:inline-flex"
            data-testid="welcome-login"
          >
            {{ t('auth.login') }}
          </RouterLink>
          <RouterLink
            to="/register"
            class="inline-flex h-10 items-center rounded-[var(--radius-control)] bg-brand px-4 font-semibold text-on-brand hover:bg-brand-strong"
            data-testid="welcome-register"
          >
            {{ t('auth.register') }}
          </RouterLink>
        </template>
      </div>
    </header>

    <main id="main" tabindex="-1">
      <!-- What it is, and the product itself running -->
      <section
        class="mx-auto grid max-w-6xl items-center gap-10 px-5 pt-8 pb-16 sm:px-8 lg:grid-cols-[1.05fr_1fr] lg:gap-14 lg:pt-14 lg:pb-24"
      >
        <div>
          <h1
            class="text-[40px] leading-[44px] font-extrabold tracking-[-0.035em] sm:text-[52px] sm:leading-[56px] lg:text-[58px] lg:leading-[62px]"
          >
            {{ t('welcome.heroTitle') }}
          </h1>
          <p class="mt-6 max-w-xl text-[17px] leading-[27px] text-[var(--ink-2)]">
            {{ t('welcome.heroText') }}
          </p>
          <div class="mt-8 flex flex-wrap gap-3">
            <RouterLink
              v-if="!auth.isAuthenticated"
              to="/register"
              :class="primaryLink"
              data-testid="welcome-hero-register"
            >
              {{ t('welcome.heroPrimary') }}
            </RouterLink>
            <RouterLink v-else to="/" :class="primaryLink">{{ t('welcome.openApp') }}</RouterLink>
            <a href="#how" :class="secondaryLink">{{ t('welcome.heroSecondary') }}</a>
          </div>
          <p class="mt-4 text-small text-[var(--muted)]">{{ t('welcome.heroNote') }}</p>
        </div>
        <WelcomeHallDemo />
      </section>

      <!-- The vocabulary of the screen -->
      <section class="border-y border-[var(--line)] bg-[var(--surface)]">
        <div class="mx-auto max-w-6xl px-5 py-12 sm:px-8 lg:py-16">
          <div class="max-w-2xl">
            <h2
              class="text-[28px] leading-9 font-extrabold tracking-[-0.03em] sm:text-[34px] sm:leading-10"
            >
              {{ t('welcome.statusesTitle') }}
            </h2>
            <p class="mt-3 text-[16px] leading-6 text-[var(--ink-2)]">
              {{ t('welcome.statusesText') }}
            </p>
          </div>
          <ul class="mt-8 grid grid-cols-2 gap-x-4 gap-y-6 sm:grid-cols-4 lg:grid-cols-7">
            <li v-for="s in statuses" :key="s.status" class="flex flex-col items-start gap-3">
              <TablePlate :number="s.number" :status="s.status" size="lg" />
              <StatusBadge :status="s.status" size="sm" />
            </li>
          </ul>
        </div>
      </section>

      <!-- How the picture gets to the screen: a real sequence, so the steps are numbered -->
      <section id="how" class="bg-[#082a25] text-[#E8F1EC]">
        <div class="mx-auto max-w-6xl px-5 py-16 sm:px-8 lg:py-24">
          <h2
            class="max-w-xl text-[32px] leading-[38px] font-extrabold tracking-[-0.03em] sm:text-[40px] sm:leading-[44px]"
          >
            {{ t('welcome.stepsTitle') }}
          </h2>
          <ol class="mt-12 grid gap-10 md:grid-cols-3 md:gap-8">
            <li v-for="n in steps" :key="n" class="relative">
              <div class="flex items-center gap-4">
                <span
                  class="tabular grid size-12 shrink-0 place-items-center rounded-[var(--radius-plate)] bg-[#3cc8ae] text-[22px] font-extrabold text-[#04251f]"
                >
                  {{ n }}
                </span>
                <span
                  v-if="n < 3"
                  class="hidden h-px flex-1 bg-[#2a5f55] md:block"
                  aria-hidden="true"
                />
              </div>
              <h3 class="mt-5 text-[20px] leading-7 font-bold tracking-[-0.015em]">
                {{ t(`welcome.step${n}Title`) }}
              </h3>
              <p class="mt-2 max-w-sm text-[16px] leading-6 text-[#a9c8bd]">
                {{ t(`welcome.step${n}Text`) }}
              </p>
            </li>
          </ol>
        </div>
      </section>

      <!-- Who gets what -->
      <section id="who" class="mx-auto max-w-6xl px-5 py-16 sm:px-8 lg:py-24">
        <h2
          class="text-[32px] leading-[38px] font-extrabold tracking-[-0.03em] sm:text-[40px] sm:leading-[44px]"
        >
          {{ t('welcome.whoTitle') }}
        </h2>

        <div class="mt-12 flex flex-col gap-16 lg:gap-24">
          <!-- owner: the numbers -->
          <article class="grid items-center gap-8 lg:grid-cols-2 lg:gap-14">
            <div class="hv-surface p-6" aria-hidden="true">
              <div class="flex h-44 items-end gap-1.5 sm:gap-2">
                <span
                  v-for="(h, i) in bars"
                  :key="i"
                  class="flex-1 rounded-t-[8px]"
                  :class="h > 80 ? 'bg-brand' : 'bg-brand-soft'"
                  :style="{ height: `${h}%` }"
                />
              </div>
              <div class="mt-3 flex justify-between text-small text-[var(--muted)]">
                <span>10:00</span><span>14:00</span><span>18:00</span><span>22:00</span>
              </div>
            </div>
            <div>
              <h3 class="text-[24px] leading-8 font-bold tracking-[-0.02em]">
                {{ t('welcome.ownerTitle') }}
              </h3>
              <p class="mt-3 max-w-lg text-[16px] leading-6 text-[var(--ink-2)]">
                {{ t('welcome.ownerText') }}
              </p>
            </div>
          </article>

          <!-- manager and host: the hall right now -->
          <article class="grid items-center gap-8 lg:grid-cols-2 lg:gap-14">
            <div class="order-2 lg:order-1">
              <h3 class="text-[24px] leading-8 font-bold tracking-[-0.02em]">
                {{ t('welcome.managerTitle') }}
              </h3>
              <p class="mt-3 max-w-lg text-[16px] leading-6 text-[var(--ink-2)]">
                {{ t('welcome.managerText') }}
              </p>
            </div>
            <div class="hv-surface order-1 flex flex-col gap-4 p-6 lg:order-2" aria-hidden="true">
              <div
                class="flex items-center gap-3 rounded-[14px] border border-red-500/40 bg-red-500/10 px-4 py-3"
              >
                <span
                  class="grid size-9 shrink-0 place-items-center rounded-full bg-status-waiting text-white"
                >
                  <Icon name="bell" :size="18" />
                </span>
                <span class="font-bold">{{
                  t('welcome.demoAlert', { number: 'T03', min: 7 })
                }}</span>
              </div>
              <div class="flex gap-3">
                <TablePlate number="T01" status="serving" />
                <TablePlate number="T02" status="free" />
                <TablePlate number="T03" status="waiting" />
                <TablePlate number="T04" status="cleaning" />
              </div>
            </div>
          </article>

          <!-- waiter: own tables on a phone -->
          <article class="grid items-center gap-8 lg:grid-cols-2 lg:gap-14">
            <div
              class="mx-auto w-full max-w-[320px] rounded-[32px] border-[6px] border-[var(--ink)] bg-[var(--bg)] p-3"
              aria-hidden="true"
            >
              <div class="hv-surface flex flex-col gap-3 p-3">
                <div class="flex items-center gap-3">
                  <TablePlate number="T03" status="waiting" size="lg" />
                  <div class="flex flex-col items-start gap-1.5">
                    <StatusBadge status="waiting" size="sm" />
                    <span class="tabular text-[22px] leading-6 font-extrabold tracking-[-0.02em]"
                      >05:12</span
                    >
                  </div>
                </div>
                <span
                  class="inline-flex h-14 items-center justify-center gap-2 rounded-[var(--radius-control)] bg-brand text-[17px] font-semibold text-on-brand"
                >
                  <Icon name="hand" :size="22" />{{ t('welcome.demoAccept') }}
                </span>
              </div>
            </div>
            <div>
              <h3 class="text-[24px] leading-8 font-bold tracking-[-0.02em]">
                {{ t('welcome.waiterTitle') }}
              </h3>
              <p class="mt-3 max-w-lg text-[16px] leading-6 text-[var(--ink-2)]">
                {{ t('welcome.waiterText') }}
              </p>
            </div>
          </article>
        </div>
        <p class="mt-14 text-small text-[var(--muted)]">{{ t('welcome.planNote') }}</p>
      </section>

      <!-- What happens to the video -->
      <section id="privacy" class="border-y border-[var(--line)] bg-[var(--surface)]">
        <div
          class="mx-auto grid max-w-6xl gap-10 px-5 py-16 sm:px-8 lg:grid-cols-2 lg:gap-14 lg:py-24"
        >
          <div>
            <h2
              class="text-[32px] leading-[38px] font-extrabold tracking-[-0.03em] sm:text-[40px] sm:leading-[44px]"
            >
              {{ t('welcome.privacyTitle') }}
            </h2>
            <p class="mt-4 max-w-lg text-[17px] leading-[27px] text-[var(--ink-2)]">
              {{ t('welcome.privacyText') }}
            </p>
          </div>
          <ul class="flex flex-col gap-4">
            <li v-for="p in privacy" :key="p.key" class="flex items-start gap-4">
              <span
                class="grid size-11 shrink-0 place-items-center rounded-[14px] bg-brand-soft text-brand"
              >
                <Icon :name="p.icon" :size="22" />
              </span>
              <span class="pt-2 text-[16px] leading-6 font-semibold">{{
                t(`welcome.${p.key}`)
              }}</span>
            </li>
          </ul>
        </div>
      </section>

      <!-- Start -->
      <section class="mx-auto max-w-6xl px-5 py-16 sm:px-8 lg:py-24">
        <div class="rounded-[28px] bg-brand px-6 py-12 text-on-brand sm:px-12 sm:py-16">
          <h2
            class="max-w-xl text-[32px] leading-[38px] font-extrabold tracking-[-0.03em] sm:text-[40px] sm:leading-[44px]"
          >
            {{ t('welcome.ctaTitle') }}
          </h2>
          <p class="mt-4 max-w-lg text-[17px] leading-[27px] opacity-90">
            {{ t('welcome.ctaText') }}
          </p>
          <div class="mt-8 flex flex-wrap items-center gap-x-6 gap-y-4">
            <RouterLink
              :to="auth.isAuthenticated ? '/' : '/register'"
              class="inline-flex h-13 items-center rounded-[var(--radius-control)] bg-white px-7 text-[16px] font-semibold text-[#0b3b34] transition-opacity hover:opacity-90"
              data-testid="welcome-cta-register"
            >
              {{ auth.isAuthenticated ? t('welcome.openApp') : t('welcome.ctaPrimary') }}
            </RouterLink>
            <RouterLink
              v-if="!auth.isAuthenticated"
              to="/login"
              class="font-semibold underline underline-offset-4"
            >
              {{ t('welcome.ctaLogin') }}
            </RouterLink>
          </div>
        </div>
      </section>
    </main>

    <footer
      class="mx-auto flex max-w-6xl flex-wrap items-center gap-4 px-5 pt-2 pb-10 text-small text-[var(--muted)] sm:px-8"
    >
      <BrandMark :size="22" :wordmark="false" />
      <span>{{ t('welcome.footer') }}</span>
    </footer>
  </div>
</template>
