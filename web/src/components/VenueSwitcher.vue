<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import Icon from '@/components/ui/Icon.vue'
import { useAuthStore } from '@/stores/auth'
import { useVenueStore } from '@/stores/venue'

/** Venue switcher (05 §3.2). Keeps the current section when switching (`/venues/1/hall` → `/venues/2/hall`). */
const { t } = useI18n()
const venues = useVenueStore()
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()

const value = computed({
  get: () => venues.current?.id ?? '',
  set: (v: number | string) => {
    if (v === 'new') {
      router.push('/venues/new')
      return
    }
    const id = Number(v)
    venues.select(id)
    const m = /^\/venues\/\d+(\/.*)?$/.exec(route.path)
    if (m) router.push(`/venues/${id}${m[1] ?? ''}`)
  },
})
</script>

<template>
  <div class="relative">
    <label for="venue-switch" class="sr-only">{{ t('common.venue') }}</label>
    <span class="pointer-events-none absolute top-1/2 left-3 -translate-y-1/2 text-[var(--muted)]"
      ><Icon name="building" :size="16"
    /></span>
    <select
      id="venue-switch"
      v-model="value"
      data-testid="venue-switch"
      class="h-10 w-full appearance-none truncate rounded-[10px] border border-[var(--line)] bg-[var(--surface-2)] pr-8 pl-9 text-body font-medium text-[var(--ink)] focus:outline-none focus-visible:ring-2 focus-visible:ring-[var(--focus)]"
    >
      <option v-if="!venues.venues.length" value="" disabled>{{ t('common.noVenues') }}</option>
      <option v-for="v in venues.venues" :key="v.id" :value="v.id">{{ v.name }}</option>
      <option v-if="auth.can('venue.create')" value="new">{{ t('venue.addOption') }}</option>
    </select>
    <span
      class="pointer-events-none absolute top-1/2 right-2.5 -translate-y-1/2 text-[var(--muted)]"
      ><Icon name="chevronDown" :size="16"
    /></span>
  </div>
</template>
