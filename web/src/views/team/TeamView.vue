<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import MembersPanel from '@/components/team/MembersPanel.vue'
import ShiftsPanel from '@/components/team/ShiftsPanel.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import Tabs from '@/components/ui/Tabs.vue'

/** Team and shifts (05 §3.8). */
type Tab = 'members' | 'shifts'
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const venueId = computed(() => Number(route.params.id))
const tab = computed<Tab>({
  get: () => (route.query.tab === 'shifts' ? 'shifts' : 'members'),
  set: (v) => void router.replace({ query: { ...route.query, tab: v } }),
})
const items = computed(() => [
  { value: 'members' as const, label: t('team.tabs.members'), testid: 'team-tab-members' },
  { value: 'shifts' as const, label: t('team.tabs.shifts'), testid: 'team-tab-shifts' },
])
</script>

<template>
  <div class="mx-auto flex max-w-3xl flex-col gap-5 p-1 sm:p-2" data-testid="team-view">
    <PageHeader :title="t('nav.team')" :subtitle="t('team.subtitle')" />
    <Tabs v-model="tab" :tabs="items" :label="t('nav.team')" />
    <MembersPanel v-if="tab === 'members'" :key="venueId" :venue-id="venueId" />
    <ShiftsPanel v-else :key="venueId" :venue-id="venueId" />
  </div>
</template>
