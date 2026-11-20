<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import BrandMark from '@/components/BrandMark.vue'
import StatusBadge from '@/components/hall/StatusBadge.vue'
import Icon from '@/components/ui/Icon.vue'

const { t } = useI18n()
const props = defineProps<{ screen: 'hall' | 'events' | 'reports' | 'waiter'; progress: number }>()
const hoverX = ref(0)
const hoverY = ref(0)
let targetHoverX = 0
let targetHoverY = 0
let hoverFrame = 0

function animateHover() {
  hoverX.value += (targetHoverX - hoverX.value) * 0.18
  hoverY.value += (targetHoverY - hoverY.value) * 0.18
  if (
    Math.abs(targetHoverX - hoverX.value) < 0.002 &&
    Math.abs(targetHoverY - hoverY.value) < 0.002
  ) {
    hoverX.value = targetHoverX
    hoverY.value = targetHoverY
    hoverFrame = 0
    return
  }
  hoverFrame = requestAnimationFrame(animateHover)
}

function scheduleHover() {
  if (!hoverFrame) hoverFrame = requestAnimationFrame(animateHover)
}

function movePhone(event: PointerEvent) {
  if (
    event.pointerType !== 'mouse' ||
    window.matchMedia('(prefers-reduced-motion: reduce)').matches
  )
    return
  const rect = (event.currentTarget as HTMLElement).getBoundingClientRect()
  targetHoverX = Math.max(-1, Math.min(1, ((event.clientX - rect.left) / rect.width - 0.5) * 2))
  targetHoverY = Math.max(-1, Math.min(1, ((event.clientY - rect.top) / rect.height - 0.5) * 2))
  scheduleHover()
}

function resetPhone() {
  targetHoverX = 0
  targetHoverY = 0
  scheduleHover()
}

onBeforeUnmount(() => {
  if (hoverFrame) cancelAnimationFrame(hoverFrame)
})
// The parent moves the whole device across the layout; these small pose changes preserve depth.
const phonePose = computed(() => {
  const poses = [
    { x: 0, y: 0, z: 6, yaw: -10, pitch: 2, scale: 1 },
    { x: 0, y: -8, z: -4, yaw: 8, pitch: -2, scale: 0.98 },
    { x: 0, y: 5, z: 3, yaw: -9, pitch: 2, scale: 0.99 },
    { x: 0, y: -6, z: -2, yaw: 6, pitch: -1, scale: 0.98 },
  ]
  const position = Math.max(0, Math.min(3, props.progress * 3))
  const index = Math.min(2, Math.floor(position))
  const t = position - index
  const eased = t * t * (3 - 2 * t)
  const from = poses[index]!
  const to = poses[index + 1]!
  const mix = (key: keyof typeof from) => from[key] + (to[key] - from[key]) * eased
  return `translate3d(${mix('x') + hoverX.value * 8}px, ${mix('y') + hoverY.value * 6}px, 0) rotateZ(${mix('z') + hoverX.value * 1.2}deg) rotateY(${mix('yaw') + hoverX.value * 9}deg) rotateX(${mix('pitch') - hoverY.value * 7}deg) scale(${mix('scale')})`
})
</script>

<template>
  <div class="phone-scene" role="img" :aria-label="t('welcome.phoneLabel')" :data-screen="screen">
    <div class="phone-glow" aria-hidden="true" />
    <div class="phone-orbit phone-orbit-one" aria-hidden="true">
      <Icon name="bell" :size="25" />
    </div>
    <div class="phone-orbit phone-orbit-two" aria-hidden="true">
      <Icon name="check" :size="27" />
    </div>
    <div class="phone-shadow" aria-hidden="true" />
    <div class="phone-float">
      <div
        class="phone-body"
        aria-hidden="true"
        :style="{ transform: phonePose }"
        @pointermove="movePhone"
        @pointerleave="resetPhone"
      >
        <span class="phone-side-key" />
        <span class="phone-volume-key" />
        <span class="phone-port" />
        <span class="phone-speaker phone-speaker-left" />
        <span class="phone-speaker phone-speaker-right" />
        <div class="phone-bezel">
          <div class="phone-screen">
            <div class="phone-status">
              <span>9:41</span><span class="phone-island" /><span class="phone-signal">●●● ▰</span>
            </div>
            <div class="phone-content">
              <div class="phone-top">
                <BrandMark :size="23" /><span class="phone-avatar">D</span>
              </div>
              <Transition name="phone-screen" mode="out-in">
                <div v-if="screen === 'hall'" class="screen-pane" key="hall">
                  <div class="phone-heading">
                    <span>{{ t('welcome.phoneHall') }}</span><span class="phone-live"
                      ><i /> LIVE</span
                    >
                  </div>
                  <p class="phone-subtitle">Demo Cafe · {{ t('welcome.phoneToday') }}</p>
                  <div class="phone-summary">
                    <span>{{ t('welcome.phoneTables') }}</span>
                    <strong>07 <small>/ 12</small></strong>
                    <div class="phone-progress"><i /></div>
                  </div>
                  <div class="phone-section-title">
                    <strong>{{ t('welcome.phoneTables') }}</strong><span>↗</span>
                  </div>
                  <div class="phone-tables">
                    <div class="phone-table"><b>01</b><StatusBadge status="free" size="sm" /></div>
                    <div class="phone-table">
                      <b>02</b><StatusBadge status="serving" size="sm" />
                    </div>
                    <div class="phone-table phone-table-alert">
                      <b>03</b><StatusBadge status="waiting" size="sm" /><small>05:12</small>
                    </div>
                    <div class="phone-table">
                      <b>04</b><StatusBadge status="seated" size="sm" />
                    </div>
                  </div>
                  <div class="phone-alert">
                    <span class="phone-alert-icon"><Icon name="bell" :size="16" /></span
                    ><span>{{ t('welcome.phoneAlert') }}<small>T03 · 05:12</small></span
                    ><span>→</span>
                  </div>
                </div>
                <div v-else-if="screen === 'events'" class="screen-pane" key="events">
                  <div class="phone-heading">{{ t('welcome.phoneAlerts') }}</div>
                  <p class="phone-subtitle">Demo Cafe · {{ t('welcome.phoneToday') }}</p>
                  <div class="phone-event-count">
                    <span>{{ t('welcome.phoneEventCount') }}</span><strong>03</strong
                    ><Icon name="bell" :size="25" />
                  </div>
                  <div class="phone-event-list">
                    <div class="phone-event urgent">
                      <span class="phone-event-icon"><Icon name="bell" :size="16" /></span
                      ><span
                        ><strong>{{ t('welcome.phoneAlert') }}</strong
                        ><small>T03 · 05:12</small></span
                      ><b>{{ t('welcome.phoneNow') }}</b>
                    </div>
                    <div class="phone-event">
                      <span class="phone-event-icon"><Icon name="check" :size="16" /></span
                      ><span
                        ><strong>{{ t('welcome.demoServe') }}</strong
                        ><small>T02 · 12:36</small></span
                      >
                    </div>
                    <div class="phone-event">
                      <span class="phone-event-icon"><Icon name="users" :size="16" /></span
                      ><span
                        ><strong>{{ t('welcome.demoSit', { number: 'T04' }) }}</strong
                        ><small>12:31</small></span
                      >
                    </div>
                  </div>
                </div>
                <div v-else-if="screen === 'reports'" class="screen-pane" key="reports">
                  <div class="phone-heading">{{ t('welcome.phoneReports') }}</div>
                  <p class="phone-subtitle">Demo Cafe · {{ t('welcome.phoneToday') }}</p>
                  <div class="phone-report-card">
                    <span>{{ t('welcome.phoneReportLoad') }}</span><strong
                      >78<small>%</small></strong
                    >
                    <div class="phone-report-chart">
                      <i
                        v-for="(height, i) in [24, 42, 31, 58, 76, 62, 91, 72, 80, 65, 88, 71]"
                        :key="i"
                        :style="{ height: `${height}%` }"
                      />
                    </div>
                  </div>
                  <div class="phone-report-metrics">
                    <div>
                      <span>{{ t('welcome.phoneTables') }}</span><strong>12</strong>
                    </div>
                    <div>
                      <span>{{ t('welcome.phoneEventCount') }}</span><strong>03</strong>
                    </div>
                  </div>
                </div>
                <div v-else class="screen-pane" key="waiter">
                  <div class="phone-heading">{{ t('welcome.phoneWaiter') }}</div>
                  <p class="phone-subtitle">Demo Cafe · {{ t('welcome.phoneToday') }}</p>
                  <div class="phone-waiter-summary">
                    <span>{{ t('welcome.phoneMyTables') }}</span><strong>04</strong
                    ><Icon name="hand" :size="25" />
                  </div>
                  <div class="phone-section-title">
                    <strong>{{ t('welcome.phoneMyTables') }}</strong><span>↗</span>
                  </div>
                  <div class="phone-waiter-card urgent">
                    <div><b>T03</b><StatusBadge status="waiting" size="sm" /></div>
                    <strong>05:12</strong
                    ><span class="phone-waiter-action"
                      ><Icon name="hand" :size="14" />{{ t('welcome.demoAccept') }}</span
                    >
                  </div>
                  <div class="phone-waiter-card">
                    <div><b>T02</b><StatusBadge status="serving" size="sm" /></div>
                    <span class="phone-waiter-time">12:36</span>
                  </div>
                  <div class="phone-waiter-card">
                    <div><b>T04</b><StatusBadge status="seated" size="sm" /></div>
                    <span class="phone-waiter-time">12:31</span>
                  </div>
                </div>
              </Transition>
            </div>
            <div class="phone-bottom">
              <span :class="{ active: screen === 'hall' }"
                ><Icon name="floor" :size="17" />{{ t('welcome.phoneHall') }}</span
              ><span :class="{ active: screen === 'events' }"
                ><Icon name="bell" :size="17" />{{ t('welcome.phoneAlerts') }}</span
              ><span :class="{ active: screen === 'reports' }"
                ><Icon name="chart" :size="17" />{{ t('welcome.phoneReports') }}</span
              ><span :class="{ active: screen === 'waiter' }"
                ><Icon name="hand" :size="17" />{{ t('welcome.phoneWaiter') }}</span
              >
            </div>
            <span class="phone-home" />
          </div>
        </div>
      </div>
    </div>
  </div>
</template>

<style scoped>
.phone-scene {
  width: 100%;
  min-height: 640px;
  position: relative;
  display: grid;
  place-items: center;
  perspective: 1200px;
  isolation: isolate;
}
.phone-float {
  transform-style: preserve-3d;
  animation: phone-idle 7.5s ease-in-out infinite;
  will-change: transform;
}
@keyframes phone-idle {
  0%,
  100% {
    transform: translate3d(0, 1px, 0) rotateZ(-0.6deg) rotateY(-1.5deg);
  }
  50% {
    transform: translate3d(0, -5px, 0) rotateZ(0.7deg) rotateY(1.5deg);
  }
}
.phone-glow {
  position: absolute;
  width: 480px;
  height: 480px;
  border-radius: 50%;
  background: radial-gradient(circle, #a8efbe 0%, #d8f8df 53%, transparent 70%);
  filter: blur(12px);
}
.phone-shadow {
  position: absolute;
  width: 280px;
  height: 65px;
  bottom: 30px;
  left: 50%;
  transform: translateX(-40%) rotate(-8deg);
  border-radius: 50%;
  background: #0b493a52;
  filter: blur(30px);
}
.phone-body {
  width: 292px;
  height: 578px;
  position: relative;
  z-index: 2;
  border-radius: 48px;
  padding: 6px;
  border: 1px solid #76e2a7;
  background: linear-gradient(
    115deg,
    #c4f8d8 0%,
    #4edb99 12%,
    #0d9c60 50%,
    #63e0a4 91%,
    #198b5e 100%
  );
  box-shadow:
    1px 1px 0 #e0ffe9,
    3px 2px 0 #07593c,
    14px 8px 0 #64dca2,
    15px 9px 0 #36be7e,
    22px 27px 39px #0b493a55,
    inset 2px 1px 2px #ffffffb8,
    inset -2px -1px 3px #003e2c99;
  transform: rotateZ(9deg) rotateY(-17deg) rotateX(4deg);
  transform-style: preserve-3d;
  will-change: transform;
}
.phone-body::before {
  content: '';
  position: absolute;
  inset: 1px;
  border-radius: 47px;
  box-shadow:
    inset 1px 1px 0 #ffffff9c,
    inset -1px -1px 0 #053d2a8c;
  pointer-events: none;
  z-index: 3;
}
.phone-side-key {
  position: absolute;
  right: -13px;
  top: 155px;
  width: 5px;
  height: 54px;
  border-radius: 3px;
  background: linear-gradient(90deg, #0d8152, #8ef0bb 60%, #25b774);
  box-shadow:
    1px 1px 0 #075a3c,
    2px 2px 3px #06432d75;
}
.phone-volume-key {
  position: absolute;
  left: -5px;
  top: 119px;
  width: 5px;
  height: 39px;
  border-radius: 3px;
  background: linear-gradient(90deg, #0c8050, #8beab4 72%, #22af6d);
  box-shadow:
    -1px 1px 0 #075a3c,
    -2px 2px 3px #06432d75;
}
.phone-volume-key::after {
  content: '';
  position: absolute;
  top: 48px;
  left: 0;
  width: 5px;
  height: 39px;
  border-radius: inherit;
  background: inherit;
  box-shadow: inherit;
}
.phone-port,
.phone-speaker {
  position: absolute;
  z-index: 4;
  bottom: -7px;
}
.phone-port {
  left: 50%;
  width: 37px;
  height: 5px;
  transform: translateX(-50%);
  border-radius: 8px;
  background: #0b5a3b;
  box-shadow: inset 0 1px 1px #063b29;
}
.phone-speaker {
  width: 27px;
  height: 4px;
  background: radial-gradient(circle, #0b6542 1px, transparent 1.5px) 0 0 / 7px 4px repeat-x;
}
.phone-speaker-left {
  left: 78px;
}
.phone-speaker-right {
  right: 78px;
}
.phone-bezel {
  height: 100%;
  border: 4px solid #111d1e;
  border-radius: 42px;
  padding: 2px;
  background: #162323;
  box-shadow:
    inset 0 0 0 1px #9caeaa,
    0 0 0 1px #0a3b2d,
    0 1px 2px #041c1c8c;
}
.phone-screen {
  position: relative;
  height: 100%;
  overflow: hidden;
  border-radius: 35px;
  background: #f5f9f7;
  color: #202638;
  font-size: 11px;
}
.phone-status {
  height: 36px;
  padding: 12px 19px 0;
  display: flex;
  justify-content: space-between;
  font-weight: 800;
  font-size: 10px;
}
.phone-island {
  position: absolute;
  width: 72px;
  height: 20px;
  top: 5px;
  left: 50%;
  transform: translateX(-50%);
  border-radius: 20px;
  background: #0b1719;
}
.phone-island::after {
  content: '';
  position: absolute;
  right: 10px;
  top: 7px;
  width: 6px;
  height: 6px;
  border-radius: 50%;
  background: radial-gradient(circle at 35% 35%, #527c87, #06151b 68%);
}
.phone-signal {
  font-size: 9px;
  letter-spacing: 1px;
}
.phone-content {
  padding: 12px 16px;
}
.phone-screen-enter-active,
.phone-screen-leave-active {
  transition:
    opacity 0.22s ease,
    transform 0.22s cubic-bezier(0.22, 1, 0.36, 1);
}
.phone-screen-enter-from {
  opacity: 0;
  transform: translateY(12px);
}
.phone-screen-leave-to {
  opacity: 0;
  transform: translateY(-12px);
}
.phone-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
}
.phone-top :deep(.text-brand) {
  color: #08c66a;
}
.phone-top :deep(span:last-child) {
  font-size: 14px;
}
.phone-avatar {
  width: 28px;
  height: 28px;
  display: grid;
  place-items: center;
  border-radius: 50%;
  background: #d3f4df;
  color: #087447;
  font-weight: 800;
}
.phone-heading {
  margin-top: 21px;
  display: flex;
  align-items: center;
  justify-content: space-between;
  font-size: 23px;
  line-height: 1.1;
  font-weight: 800;
  letter-spacing: -0.04em;
}
.phone-live {
  display: flex;
  align-items: center;
  gap: 4px;
  padding: 5px 7px;
  border-radius: 20px;
  background: #dcf7e5;
  color: #08874b;
  font-size: 8px;
  letter-spacing: 0;
}
.phone-live i {
  width: 5px;
  height: 5px;
  border-radius: 50%;
  background: #08c66a;
}
.phone-subtitle {
  margin: 6px 0 15px;
  color: #77847d;
  font-size: 9px;
}
.phone-summary {
  padding: 15px;
  border-radius: 17px;
  background: linear-gradient(130deg, #0ac769, #08a95b);
  color: white;
  box-shadow: 0 10px 18px #04a85b33;
}
.phone-summary > span {
  display: block;
  font-size: 10px;
  opacity: 0.86;
}
.phone-summary strong {
  display: block;
  margin-top: 3px;
  font-size: 31px;
  line-height: 1;
}
.phone-summary small {
  font-size: 15px;
  opacity: 0.68;
}
.phone-progress {
  height: 5px;
  margin-top: 13px;
  border-radius: 10px;
  background: #ffffff65;
}
.phone-progress i {
  display: block;
  width: 58%;
  height: 100%;
  border-radius: inherit;
  background: white;
}
.phone-section-title {
  margin: 17px 0 9px;
  display: flex;
  justify-content: space-between;
  font-size: 13px;
}
.phone-section-title span {
  color: #08a95b;
}
.phone-tables {
  display: grid;
  grid-template-columns: repeat(2, minmax(0, 1fr));
  gap: 8px;
}
.phone-table {
  height: 75px;
  padding: 9px;
  border: 1px solid #e5efe8;
  border-radius: 13px;
  background: white;
  box-shadow: 0 3px 8px #264f2e0a;
}
.phone-table b {
  display: block;
  margin-bottom: 5px;
  font-size: 13px;
}
.phone-table :deep(.inline-flex) {
  gap: 2px;
  padding: 2px 4px;
  font-size: 8px;
}
.phone-table :deep(svg) {
  width: 9px;
  height: 9px;
}
.phone-table-alert {
  border-color: #f8cf9d;
  background: #fffbf5;
}
.phone-table small {
  margin-left: 4px;
  font-size: 8px;
  color: #b67516;
}
.phone-alert {
  margin-top: 12px;
  padding: 9px;
  display: flex;
  align-items: center;
  gap: 8px;
  border-radius: 12px;
  background: #fff5e5;
  color: #6b4a13;
  font-weight: 750;
}
.phone-alert > span:nth-child(2) {
  flex: 1;
}
.phone-alert small {
  display: block;
  font-size: 8px;
  font-weight: 500;
}
.phone-alert-icon {
  width: 27px;
  height: 27px;
  display: grid;
  place-items: center;
  flex: none;
  border-radius: 9px;
  background: #ffe5bc;
}
.phone-event-count {
  position: relative;
  margin: 18px 0;
  padding: 16px;
  min-height: 104px;
  border-radius: 17px;
  background: linear-gradient(130deg, #0ac769, #08a95b);
  color: white;
  box-shadow: 0 10px 18px #04a85b33;
}
.phone-event-count span {
  display: block;
  opacity: 0.85;
}
.phone-event-count strong {
  display: block;
  margin-top: 4px;
  font-size: 38px;
  line-height: 1;
}
.phone-event-count svg {
  position: absolute;
  right: 18px;
  top: 25px;
}
.phone-event-list {
  display: grid;
  gap: 9px;
}
.phone-event {
  min-height: 65px;
  display: flex;
  align-items: center;
  gap: 9px;
  padding: 10px;
  border-radius: 13px;
  background: white;
  box-shadow: 0 3px 12px #264f2e0b;
}
.phone-event.urgent {
  background: #fff5e5;
}
.phone-event-icon {
  width: 31px;
  height: 31px;
  display: grid;
  place-items: center;
  flex: none;
  border-radius: 9px;
  background: #def6e7;
  color: #08a95b;
}
.phone-event.urgent .phone-event-icon {
  background: #ffe5bc;
  color: #b67516;
}
.phone-event > span:nth-child(2) {
  min-width: 0;
  flex: 1;
}
.phone-event strong {
  display: block;
  font-size: 10px;
  line-height: 1.2;
}
.phone-event small {
  display: block;
  margin-top: 4px;
  color: #7a8982;
  font-size: 8px;
}
.phone-event b {
  color: #b67516;
  font-size: 8px;
}
.phone-report-card {
  margin-top: 18px;
  padding: 16px;
  border-radius: 17px;
  background: white;
  box-shadow: 0 8px 25px #264f2e12;
}
.phone-report-card > span {
  color: #65776b;
}
.phone-report-card strong {
  display: block;
  margin: 5px 0 10px;
  font-size: 36px;
  line-height: 1;
}
.phone-report-card strong small {
  color: #08a95b;
  font-size: 18px;
}
.phone-report-chart {
  height: 125px;
  display: flex;
  align-items: end;
  gap: 5px;
}
.phone-report-chart i {
  flex: 1;
  border-radius: 5px 5px 2px 2px;
  background: #c9f1d6;
}
.phone-report-chart i:nth-child(4n),
.phone-report-chart i:nth-child(7) {
  background: #08c66a;
}
.phone-report-metrics {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 9px;
  margin-top: 10px;
}
.phone-report-metrics div {
  padding: 13px;
  border-radius: 13px;
  background: white;
}
.phone-report-metrics span {
  display: block;
  color: #65776b;
  font-size: 9px;
}
.phone-report-metrics strong {
  display: block;
  margin-top: 7px;
  font-size: 22px;
}
.phone-waiter-summary {
  position: relative;
  margin: 18px 0;
  min-height: 100px;
  padding: 16px;
  border-radius: 17px;
  background: linear-gradient(130deg, #0ac769, #08a95b);
  color: #fff;
  box-shadow: 0 10px 18px #04a85b33;
}
.phone-waiter-summary span {
  display: block;
  opacity: 0.85;
}
.phone-waiter-summary strong {
  display: block;
  margin-top: 4px;
  font-size: 38px;
  line-height: 1;
}
.phone-waiter-summary svg {
  position: absolute;
  right: 18px;
  top: 25px;
}
.phone-waiter-card {
  display: flex;
  align-items: center;
  justify-content: space-between;
  flex-wrap: wrap;
  gap: 7px;
  min-height: 64px;
  margin-top: 8px;
  padding: 11px;
  border-radius: 13px;
  background: #fff;
  box-shadow: 0 3px 12px #264f2e0b;
}
.phone-waiter-card.urgent {
  background: #fff8ee;
  border: 1px solid #f6d9af;
}
.phone-waiter-card > div {
  display: flex;
  align-items: center;
  gap: 6px;
}
.phone-waiter-card b {
  font-size: 13px;
}
.phone-waiter-card :deep(.inline-flex) {
  gap: 2px;
  padding: 2px 4px;
  font-size: 8px;
}
.phone-waiter-card :deep(svg) {
  width: 9px;
  height: 9px;
}
.phone-waiter-card > strong {
  color: #b67516;
  font-size: 12px;
}
.phone-waiter-action {
  display: flex;
  align-items: center;
  justify-content: center;
  gap: 5px;
  width: 100%;
  height: 28px;
  border-radius: 8px;
  background: #08c66a;
  color: #fff;
  font-weight: 700;
}
.phone-waiter-action svg {
  width: 13px !important;
  height: 13px !important;
}
.phone-waiter-time {
  color: #809087;
  font-size: 9px;
}
.phone-report-note {
  display: flex;
  gap: 8px;
  align-items: center;
  margin-top: 15px;
  padding: 12px;
  border-radius: 13px;
  background: #e1f7e8;
  color: #087447;
  font-weight: 700;
}
.phone-bottom {
  position: absolute;
  left: 0;
  right: 0;
  bottom: 12px;
  display: flex;
  align-items: center;
  justify-content: space-around;
  padding: 7px 10px;
  border-top: 1px solid #edf0ed;
  background: white;
}
.phone-bottom span {
  display: grid;
  justify-items: center;
  gap: 2px;
  color: #9aa5a0;
  font-size: 8px;
}
.phone-bottom .active {
  color: #08aa5f;
}
.phone-home {
  position: absolute;
  bottom: 4px;
  left: 50%;
  transform: translateX(-50%);
  width: 70px;
  height: 3px;
  border-radius: 4px;
  background: #162724;
}
.phone-orbit {
  position: absolute;
  z-index: 3;
  display: grid;
  place-items: center;
  width: 58px;
  height: 58px;
  border-radius: 18px;
  background: #fff;
  color: #09b969;
  box-shadow: 0 16px 36px #27774728;
}
.phone-orbit-one {
  top: 90px;
  right: 50px;
  transform: rotate(13deg);
}
.phone-orbit-two {
  bottom: 115px;
  left: 25px;
  transform: rotate(-12deg);
}
@media (max-width: 767px) {
  .phone-scene {
    min-height: 640px;
    width: 139%;
    margin-left: -19.5%;
    transform: scale(0.72);
    transform-origin: center top;
  }
  .phone-glow {
    width: 340px;
    height: 380px;
  }
  .phone-orbit-one {
    right: 8%;
  }
  .phone-orbit-two {
    left: 6%;
  }
}
@media (max-width: 390px) {
  .phone-scene {
    transform: scale(0.68);
  }
}
@media (prefers-reduced-motion: reduce) {
  .phone-float {
    animation: none;
  }
  .phone-body {
    animation: none;
    transform: rotateZ(9deg) rotateY(-17deg) rotateX(4deg) !important;
  }
  .screen-pane {
    animation: none;
  }
}
</style>
