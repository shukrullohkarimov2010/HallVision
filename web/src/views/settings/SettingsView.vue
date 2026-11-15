<script setup lang="ts">
import { computed, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import DevicesTab from '@/components/settings/DevicesTab.vue'
import GeneralTab from '@/components/settings/GeneralTab.vue'
import PrivacyTab from '@/components/settings/PrivacyTab.vue'
import RulesTab from '@/components/settings/RulesTab.vue'
import ThresholdsTab from '@/components/settings/ThresholdsTab.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import Tabs from '@/components/ui/Tabs.vue'
import { useVenueStore } from '@/stores/venue'

/** Venue settings (05 §3.7): general, thresholds, notification rules, privacy, cameras and devices. */
type Tab = 'general' | 'thresholds' | 'notifications' | 'privacy' | 'devices'
const TABS: Tab[] = ['general', 'thresholds', 'notifications', 'privacy', 'devices']

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const venues = useVenueStore()

const venueId = computed(() => Number(route.params.id))
const venue = computed(() => venues.byId(venueId.value))
const tab = computed<Tab>({
  get: () => (TABS.includes(route.query.tab as Tab) ? (route.query.tab as Tab) : 'general'),
  set: (v) => void router.replace({ query: { ...route.query, tab: v } }),
})
const tabItems = computed(() =>
  TABS.map((v) => ({ value: v, label: t(`settings.tabs.${v}`), testid: `settings-tab-${v}` })),
)

onMounted(() => void venues.load())
</script>

<template>
  <div class="mx-auto flex max-w-3xl flex-col gap-5 p-1 sm:p-2" data-testid="settings-view">
    <PageHeader :title="t('settings.title')" :subtitle="venue?.name ?? t('settings.subtitle')" />
    <Tabs v-model="tab" :tabs="tabItems" :label="t('settings.title')" />

    <ErrorState v-if="venues.error && !venue" @retry="venues.load(true)" />
    <div v-else-if="!venue" class="hv-surface flex flex-col gap-4 p-5">
      <Skeleton v-for="i in 4" :key="i" block height="44px" />
    </div>
    <template v-else>
      <GeneralTab v-if="tab === 'general'" :venue="venue" />
      <ThresholdsTab v-else-if="tab === 'thresholds'" :venue-id="venue.id" />
      <RulesTab v-else-if="tab === 'notifications'" :venue-id="venue.id" />
      <PrivacyTab v-else-if="tab === 'privacy'" :venue-id="venue.id" />
      <DevicesTab v-else :venue-id="venue.id" />
    </template>
  </div>
</template>
