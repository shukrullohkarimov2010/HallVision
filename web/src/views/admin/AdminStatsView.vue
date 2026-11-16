<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { adminApi, type AdminStats } from '@/api/admin'
import ErrorState from '@/components/ui/ErrorState.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { formatDateTime } from '@/lib/time'

/** Super admin: system numbers (05 §3.12), refreshed every 30 s. */
const { t, locale } = useI18n()
const stats = ref<AdminStats | null>(null)
const failed = ref(false)
let timer: ReturnType<typeof setInterval> | null = null

async function load(): Promise<void> {
  try {
    stats.value = await adminApi.stats()
    failed.value = false
  } catch {
    failed.value = !stats.value
  }
}
onMounted(() => {
  void load()
  timer = setInterval(() => void load(), 30_000)
})
onBeforeUnmount(() => timer && clearInterval(timer))

const n = (v: number | null | undefined) =>
  v === null || v === undefined
    ? '—'
    : new Intl.NumberFormat(locale.value === 'tg' ? 'tg-TJ' : locale.value).format(v)
</script>

<template>
  <div class="flex flex-col gap-5" data-testid="admin-stats">
    <PageHeader :title="t('admin.stats')" :subtitle="t('admin.statsSubtitle')">
      <p v-if="stats" class="tabular text-small text-[var(--muted)]">
        {{ `${formatDateTime(stats.server_time, 'UTC', locale)} UTC` }}
      </p>
    </PageHeader>
    <ErrorState v-if="failed" @retry="load" />
    <div v-else-if="!stats" class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
      <Skeleton v-for="i in 8" :key="i" block height="92px" />
    </div>
    <template v-else>
      <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <div class="hv-surface p-4" data-testid="admin-stat-orgs">
          <p class="text-small text-[var(--muted)]">{{ t('admin.organizations') }}</p>
          <p class="tabular text-[28px] leading-9 font-semibold">
            {{ n(stats.organizations.total) }}
          </p>
          <p class="tabular text-small text-[var(--muted)]">
            {{ t('organization.status.active') }} {{ n(stats.organizations.active) }} ·
            {{ t('organization.status.trial') }} {{ n(stats.organizations.trial) }}
          </p>
        </div>
        <div class="hv-surface p-4" data-testid="admin-stat-devices">
          <p class="text-small text-[var(--muted)]">{{ t('admin.devices') }}</p>
          <p class="tabular text-[28px] leading-9 font-semibold">
            {{ n(stats.devices.online)
            }}<span class="text-body font-normal text-[var(--muted)]">
              / {{ n(stats.devices.total) }}</span
            >
          </p>
          <p class="text-small text-[var(--muted)]">{{ t('admin.onlineNow') }}</p>
        </div>
        <div class="hv-surface p-4" data-testid="admin-stat-cameras">
          <p class="text-small text-[var(--muted)]">{{ t('organization.usage.cameras') }}</p>
          <p class="tabular text-[28px] leading-9 font-semibold">{{ n(stats.cameras) }}</p>
          <p class="tabular text-small text-[var(--muted)]">
            {{ t('organization.usage.venues') }}: {{ n(stats.venues) }}
          </p>
        </div>
        <div class="hv-surface p-4" data-testid="admin-stat-events">
          <p class="text-small text-[var(--muted)]">{{ t('admin.events24h') }}</p>
          <p class="tabular text-[28px] leading-9 font-semibold">{{ n(stats.events_last_24h) }}</p>
        </div>
      </div>
      <section>
        <h3 class="mb-2 font-semibold">{{ t('admin.queues') }}</h3>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4" data-testid="admin-queues">
          <div
            v-for="(size, name) in stats.queues"
            :key="name"
            class="hv-surface flex items-baseline justify-between p-4"
          >
            <span class="font-medium">{{ name }}</span>
            <span
              class="tabular text-[20px] font-semibold"
              :class="size !== null && size > 1000 ? 'text-status-waiting' : ''"
              >{{ n(size) }}</span
            >
          </div>
        </div>
      </section>
    </template>
  </div>
</template>
