<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import type { TableStatus } from '@/api/types'
import BrandMark from '@/components/BrandMark.vue'
import LocaleSwitch from '@/components/LocaleSwitch.vue'
import StatusBadge from '@/components/hall/StatusBadge.vue'
import TablePlate from '@/components/hall/TablePlate.vue'
import Icon from '@/components/ui/Icon.vue'
import WelcomeHallDemo from '@/components/welcome/WelcomeHallDemo.vue'
import WelcomePhone from '@/components/welcome/WelcomePhone.vue'
import { useAuthStore } from '@/stores/auth'

/**
 * Public first page (before sign-up): what the product is, in the order a restaurant owner asks it:
 * what will I see, how does it get there, who uses it, what happens to my video, how do I start.
 */
const { t } = useI18n()
const auth = useAuthStore()
const story = ref<HTMLElement | null>(null)
const eventsPanel = ref<HTMLElement | null>(null)
const reportsPanel = ref<HTMLElement | null>(null)
const waiterPanel = ref<HTMLElement | null>(null)
const phoneScreen = ref<'hall' | 'events' | 'reports' | 'waiter'>('hall')
const phoneProgress = ref(0)
const phoneVisibility = ref(1)
const reducedMotion = ref(false)
const phoneOffset = computed(() => {
  if (reducedMotion.value)
    return phoneScreen.value === 'events' || phoneScreen.value === 'waiter' ? -100 : 0
  const position = Math.max(0, Math.min(3, phoneProgress.value * 3))
  const segment = Math.min(2, Math.floor(position))
  const t = position - segment
  const eased = t * t * (3 - 2 * t)
  return segment % 2 === 0 ? -100 * eased : -100 * (1 - eased)
})
let scrollFrame = 0
let motionFrame = 0
let targetPhoneProgress = 0

function animatePhone() {
  const difference = targetPhoneProgress - phoneProgress.value
  if (Math.abs(difference) < 0.001) {
    phoneProgress.value = targetPhoneProgress
    motionFrame = 0
    return
  }
  phoneProgress.value += difference * 0.22
  motionFrame = requestAnimationFrame(animatePhone)
}

function updatePhone() {
  scrollFrame = 0
  if (!story.value || !eventsPanel.value || !reportsPanel.value || !waiterPanel.value) return
  const threshold = window.innerHeight * 0.58
  phoneScreen.value =
    waiterPanel.value.getBoundingClientRect().top < threshold
      ? 'waiter'
      : reportsPanel.value.getBoundingClientRect().top < threshold
        ? 'reports'
        : eventsPanel.value.getBoundingClientRect().top < threshold
          ? 'events'
          : 'hall'
  const positions = [
    story.value.getBoundingClientRect().top + window.scrollY,
    ...[eventsPanel.value, reportsPanel.value, waiterPanel.value].map(
      (panel) =>
        panel.getBoundingClientRect().top +
        window.scrollY +
        panel.offsetHeight / 2 -
        window.innerHeight / 2,
    ),
  ]
  const segment = Math.min(
    2,
    Math.max(0, positions.findIndex((point) => point > window.scrollY) - 1),
  )
  const lastSegment = window.scrollY >= positions[3]!
  const span = Math.max(1, positions[segment + 1]! - positions[segment]!)
  targetPhoneProgress = lastSegment
    ? 1
    : Math.max(0, Math.min(1, (segment + (window.scrollY - positions[segment]!) / span) / 3))
  if (reducedMotion.value) phoneProgress.value = targetPhoneProgress
  else if (!motionFrame) motionFrame = requestAnimationFrame(animatePhone)
  phoneVisibility.value = Math.max(
    0,
    Math.min(1, (story.value.getBoundingClientRect().bottom - 100) / 400),
  )
}
function schedulePhoneUpdate() {
  if (!scrollFrame) scrollFrame = requestAnimationFrame(updatePhone)
}
onMounted(() => {
  reducedMotion.value = window.matchMedia('(prefers-reduced-motion: reduce)').matches
  updatePhone()
  window.addEventListener('scroll', schedulePhoneUpdate, { passive: true })
  window.addEventListener('resize', schedulePhoneUpdate)
})
onBeforeUnmount(() => {
  window.removeEventListener('scroll', schedulePhoneUpdate)
  window.removeEventListener('resize', schedulePhoneUpdate)
  if (scrollFrame) cancelAnimationFrame(scrollFrame)
  if (motionFrame) cancelAnimationFrame(motionFrame)
})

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
const orbitOuter = [
  'floor',
  'bell',
  'chart',
  'team',
  'clock',
  'utensils',
  'shield',
  'events',
  'eye',
  'hand',
  'check',
  'setup',
  'overview',
  'video',
  'calendar',
  'users',
  'broom',
  'monitor',
  'sparkles',
  'walk',
  'building',
  'alert',
  'user',
  'wifi',
  'cpu',
  'qr',
]
const orbitInner = [
  'setup',
  'users',
  'calendar',
  'overview',
  'video',
  'walk',
  'broom',
  'monitor',
  'bell',
  'floor',
  'chart',
  'team',
  'clock',
  'utensils',
  'shield',
  'events',
  'eye',
  'hand',
]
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
  <div data-testid="welcome" class="welcome-page min-h-dvh bg-[var(--bg)] text-[var(--ink)]">
    <a
      href="#main"
      class="sr-only z-[70] rounded-lg bg-[var(--surface)] px-3 py-2 focus:not-sr-only focus:fixed focus:top-2 focus:left-2"
    >
      {{ t('common.skipToContent') }}
    </a>

    <header class="welcome-header mx-auto flex max-w-6xl items-center gap-3 px-5 py-5 sm:px-8">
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
        ref="story"
        class="welcome-hero mx-auto max-w-6xl px-5 pt-8 pb-16 sm:px-8 lg:pt-14 lg:pb-24"
      >
        <div
          class="phone-sticky"
          :style="{ transform: `translateX(${phoneOffset}%)`, opacity: phoneVisibility }"
        >
          <WelcomePhone :screen="phoneScreen" :progress="phoneProgress" />
        </div>
        <div class="story-copy">
          <div class="story-intro">
            <span class="story-index">01 / 04</span>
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
            <p class="story-scroll-hint">
              {{ t('welcome.phoneScrollHint') }} <span aria-hidden="true">↓</span>
            </p>
          </div>
          <div class="story-panels">
            <div ref="eventsPanel" class="story-panel">
              <span class="story-index">02 / 04</span>
              <h2>{{ t('welcome.phoneStoryEventsTitle') }}</h2>
              <p>{{ t('welcome.phoneStoryEventsText') }}</p>
            </div>
            <div ref="reportsPanel" class="story-panel">
              <span class="story-index">03 / 04</span>
              <h2>{{ t('welcome.phoneStoryReportsTitle') }}</h2>
              <p>{{ t('welcome.phoneStoryReportsText') }}</p>
            </div>
            <div ref="waiterPanel" class="story-panel">
              <span class="story-index">04 / 04</span>
              <h2>{{ t('welcome.phoneStoryWaiterTitle') }}</h2>
              <p>{{ t('welcome.phoneStoryWaiterText') }}</p>
            </div>
          </div>
        </div>
      </section>

      <!-- The vocabulary of the screen -->
      <section class="welcome-statuses border-y border-[var(--line)] bg-[var(--surface)]">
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
      <section id="how" class="welcome-steps">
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
                  class="step-number tabular grid size-12 shrink-0 place-items-center text-[22px] font-extrabold"
                >
                  {{ n }}
                </span>
                <span
                  v-if="n < 3"
                  class="hidden h-px flex-1 bg-[#cce8d5] md:block"
                  aria-hidden="true"
                />
              </div>
              <h3 class="mt-5 text-[20px] leading-7 font-bold tracking-[-0.015em]">
                {{ t(`welcome.step${n}Title`) }}
              </h3>
              <p class="mt-2 max-w-sm text-[16px] leading-6 text-[var(--ink-2)]">
                {{ t(`welcome.step${n}Text`) }}
              </p>
            </li>
          </ol>
        </div>
      </section>

      <!-- Who gets what -->
      <section id="who" class="welcome-who mx-auto max-w-6xl px-5 py-16 sm:px-8 lg:py-24">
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
            <div class="order-1 lg:order-2"><WelcomeHallDemo /></div>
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
      <section
        id="privacy"
        class="welcome-privacy border-y border-[var(--line)] bg-[var(--surface)]"
      >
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
      <section class="welcome-cta">
        <div class="cta-orbit-scene">
          <div class="cta-orbit cta-orbit-outer" aria-hidden="true">
            <span
              v-for="(icon, index) in orbitOuter"
              :key="index"
              class="cta-orbit-position"
              :style="{ '--angle': `${(index * 360) / orbitOuter.length}deg` }"
              ><span class="cta-orbit-icon"><Icon :name="icon" :size="42" /></span
            ></span>
          </div>
          <div class="cta-orbit cta-orbit-inner" aria-hidden="true">
            <span
              v-for="(icon, index) in orbitInner"
              :key="index"
              class="cta-orbit-position"
              :style="{ '--angle': `${(index * 360) / orbitInner.length}deg` }"
              ><span class="cta-orbit-icon"><Icon :name="icon" :size="42" /></span
            ></span>
          </div>
          <div class="cta-content">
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
        </div>
      </section>
    </main>

    <footer
      class="welcome-footer mx-auto flex max-w-6xl flex-wrap items-center gap-4 px-5 pt-2 pb-10 text-small text-[var(--muted)] sm:px-8"
    >
      <BrandMark :size="22" :wordmark="false" />
      <span>{{ t('welcome.footer') }}</span>
    </footer>
  </div>
</template>

<style scoped>
.welcome-page {
  --bg: #ecfff0;
  --surface: #fff;
  --surface-2: #f4fbf5;
  --ink: #202638;
  --ink-2: #526176;
  --muted: #718078;
  --line: #e5efe8;
  --line-strong: #d5e8da;
  --radius-control: 999px;
  --radius-plate: 18px;
  background: #ecfff0;
  color: var(--ink);
  overflow: clip;
}
.welcome-page :is(a, button):focus-visible {
  outline: 3px solid #008f4b;
  outline-offset: 4px;
}
.welcome-page :is(a, button) {
  transition:
    color 0.25s,
    background-color 0.25s,
    border-color 0.25s,
    transform 0.3s cubic-bezier(0.22, 1, 0.36, 1),
    box-shadow 0.3s;
}
.welcome-page a:hover {
  transform: translateY(-2px);
}
.welcome-header {
  max-width: 1248px;
  min-height: 92px;
}
.welcome-header nav a {
  font-size: 14px;
}
.welcome-page :deep(.bg-brand) {
  background-color: #08c66a;
}
.welcome-page :deep(.text-brand) {
  color: #059950;
}
.welcome-page :deep(.bg-brand-soft) {
  background-color: #d8f7e3;
}
.welcome-page :deep(.hover\:bg-brand-strong:hover) {
  background-color: #05ad5b;
}
.welcome-hero {
  display: grid;
  grid-template-columns: minmax(0, 1fr);
  max-width: 1248px;
  min-height: 620px;
  position: relative;
}
.welcome-hero::before {
  content: '';
  position: absolute;
  width: 440px;
  height: 440px;
  right: -150px;
  top: 30px;
  border-radius: 50%;
  background: #d3f9dd;
  filter: blur(3px);
  pointer-events: none;
}
.welcome-hero h1 {
  max-width: 650px;
  font-size: clamp(42px, 5.2vw, 70px);
  line-height: 1.05;
  letter-spacing: -0.055em;
}
.welcome-hero p {
  max-width: 510px;
}
.story-copy {
  grid-area: 1 / 1;
  min-width: 0;
}
.story-intro {
  width: 50%;
  min-height: 690px;
  display: flex;
  flex-direction: column;
  justify-content: center;
  align-items: flex-start;
}
.phone-sticky {
  grid-area: 1 / 1;
  position: sticky;
  top: 72px;
  width: 50%;
  height: 640px;
  justify-self: end;
  align-self: start;
  z-index: 2;
}
.story-panel {
  width: 50%;
  min-height: 550px;
  display: flex;
  flex-direction: column;
  justify-content: center;
  align-items: flex-start;
  border-top: 1px solid #cdebd5;
}
.story-panel:nth-child(odd) {
  margin-left: auto;
}
.story-index {
  color: #07a757;
  font-size: 13px;
  font-weight: 800;
  letter-spacing: 0.12em;
}
.story-scroll-hint {
  display: flex;
  align-items: center;
  gap: 10px;
  margin-top: 26px;
  color: #078849 !important;
  font-size: 13px !important;
  font-weight: 700;
}
.story-scroll-hint span {
  display: inline-grid;
  width: 25px;
  height: 25px;
  place-items: center;
  border: 1px solid #a9dfbb;
  border-radius: 50%;
}
.story-panel h2 {
  max-width: 560px;
  margin-top: 16px;
  font-size: clamp(34px, 3.5vw, 52px);
  line-height: 1.08;
  font-weight: 800;
  letter-spacing: -0.045em;
}
.story-panel p {
  margin-top: 20px;
  font-size: 18px;
  line-height: 1.55;
  color: var(--ink-2);
}
@media (min-width: 768px) and (max-width: 1023px) {
  .welcome-hero h1 {
    font-size: clamp(38px, 4.4vw, 48px);
  }
  .phone-sticky :deep(.phone-scene) {
    transform: scale(0.82);
    transform-origin: center top;
  }
}
.welcome-statuses,
.welcome-privacy {
  border: 0;
  background: transparent;
}
.welcome-statuses > div {
  max-width: 1184px;
  background: #fff;
  border-radius: 32px;
  box-shadow: 0 20px 60px #447b4f0b;
}
.welcome-statuses ul li {
  padding: 16px 10px;
  border-radius: 20px;
  background: #f7fbf8;
  transition:
    transform 0.35s cubic-bezier(0.22, 1, 0.36, 1),
    background 0.35s;
}
.welcome-statuses ul li:hover {
  transform: translateY(-5px);
  background: #eaf9ee;
}
.welcome-steps {
  color: var(--ink);
}
.welcome-steps > div {
  max-width: 1184px;
}
.welcome-steps ol {
  gap: 20px;
}
.welcome-steps li {
  background: #fff;
  padding: 28px;
  border-radius: 28px;
  box-shadow: 0 16px 48px #447b4f0d;
  transition: transform 0.35s cubic-bezier(0.22, 1, 0.36, 1);
}
.welcome-steps li:hover {
  transform: translateY(-6px);
}
.step-number {
  color: #087d43;
  background: #d8f8e3;
  border-radius: 16px;
}
.welcome-who {
  max-width: 1184px;
}
.welcome-who article {
  padding: clamp(24px, 4vw, 48px);
  background: #fff;
  border-radius: 32px;
}
.welcome-who article .hv-surface {
  background: #f3fbf5;
  border: 0;
  border-radius: 24px;
}
.welcome-privacy > div {
  max-width: 1184px;
  background: #d9f9e3;
  border-radius: 32px;
}
.welcome-privacy li {
  padding: 12px;
  background: #fff;
  border-radius: 20px;
}
.welcome-cta {
  width: 100%;
  padding-block: clamp(56px, 6vw, 104px);
}
.cta-orbit-scene {
  --outer-radius: clamp(440px, 44vw, 800px);
  --inner-radius: calc(var(--outer-radius) - 205px);
  position: relative;
  display: grid;
  min-height: calc(var(--outer-radius) + var(--outer-radius) + 160px);
  place-items: center;
  overflow: hidden;
  background: #ecfff0;
  isolation: isolate;
}
.cta-content {
  position: relative;
  z-index: 1;
  width: min(calc(100% - 48px), calc(var(--inner-radius) + var(--inner-radius) - 120px), 780px);
  padding: 48px 0;
  text-align: center;
}
.cta-content h2 {
  max-width: 780px;
  margin-inline: auto;
  color: #00ae5b;
  font-size: clamp(44px, 4.4vw, 82px);
  line-height: 1.02;
  letter-spacing: -0.045em;
}
.cta-content p {
  max-width: 560px;
  margin-top: 30px;
  margin-right: auto;
  margin-left: auto;
  color: #263248;
  font-size: 22px;
  line-height: 1.4;
}
.cta-content > div {
  justify-content: center;
}
.cta-content a:first-child {
  background: #08b960;
  color: white;
}
.cta-content a:last-child {
  color: #087d43;
}
.cta-orbit {
  position: absolute;
  inset: 0;
  pointer-events: none;
}
@property --orbit-turn {
  syntax: '<angle>';
  inherits: false;
  initial-value: 0deg;
}
.cta-orbit-position {
  --orbit-angle: calc(var(--angle) + var(--orbit-turn));
  position: absolute;
  top: calc(50% + sin(var(--orbit-angle)) * var(--outer-radius));
  left: calc(50% + cos(var(--orbit-angle)) * var(--outer-radius));
  transform: translate(-50%, -50%);
  animation: cta-orbit-turn 90s linear infinite;
}
.cta-orbit-inner .cta-orbit-position {
  top: calc(50% + sin(var(--orbit-angle)) * var(--inner-radius));
  left: calc(50% + cos(var(--orbit-angle)) * var(--inner-radius));
  animation-direction: reverse;
  animation-duration: 68s;
}
.cta-orbit-icon {
  display: grid;
  width: 112px;
  height: 112px;
  place-items: center;
  border-radius: 50%;
  color: #00b669;
  background: #ffffffa1;
}
@keyframes cta-orbit-turn {
  to {
    --orbit-turn: 360deg;
  }
}
@media (max-width: 767px) {
  .cta-orbit-scene {
    --outer-radius: 330px;
    --inner-radius: 260px;
    min-height: 780px;
  }
  .cta-orbit-icon {
    width: 54px;
    height: 54px;
  }
  .cta-orbit-icon :deep(svg) {
    width: 28px;
    height: 28px;
  }
  .cta-content {
    width: min(100% - 48px, 390px);
  }
  .cta-content h2 {
    font-size: clamp(38px, 10vw, 52px);
  }
  .cta-content p {
    font-size: 17px;
  }
}
.welcome-footer {
  max-width: 1248px;
  padding-top: 24px;
}
@media (max-width: 767px) {
  .welcome-header {
    min-height: 76px;
  }
  .welcome-hero {
    min-height: 0;
    display: flex;
    flex-direction: column;
    gap: 0;
  }
  .story-copy {
    display: contents;
  }
  .story-intro {
    order: 1;
    width: 100%;
    min-height: 0;
    padding: 30px 0 0;
  }
  .phone-sticky {
    order: 2;
    top: 30px;
    width: 100%;
    height: 470px;
    margin-left: 0;
    margin-bottom: 0;
    z-index: 2;
    transform: none !important;
  }
  .story-panels {
    order: 3;
    width: 100%;
  }
  .story-panel {
    width: 100%;
    display: block;
    min-height: 750px;
    padding: 490px 0 40px;
  }
  .story-panel:nth-child(odd) {
    margin-left: 0;
  }
  .welcome-statuses > div,
  .welcome-privacy > div {
    border-radius: 26px;
  }
  .welcome-who article {
    gap: 24px;
  }
}
@media (prefers-reduced-motion: no-preference) {
  .story-intro {
    animation: welcome-rise 0.65s cubic-bezier(0.22, 1, 0.36, 1) both;
  }
  @keyframes welcome-rise {
    from {
      opacity: 0;
      transform: translateY(20px);
    }
    to {
      opacity: 1;
      transform: translateY(0);
    }
  }
}
@media (prefers-reduced-motion: reduce) {
  .welcome-page *,
  .welcome-page *::before,
  .welcome-page *::after {
    scroll-behavior: auto !important;
    transition-duration: 0.01ms !important;
    animation-duration: 0.01ms !important;
  }
}
</style>
