<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import type { WorkingHours } from '@/api/types'
import { venuesApi } from '@/api/venues'
import WorkingHoursEditor from '@/components/WorkingHoursEditor.vue'
import Button from '@/components/ui/Button.vue'
import Input from '@/components/ui/Input.vue'
import Select from '@/components/ui/Select.vue'
import { useForm } from '@/composables/useForm'
import { COUNTRIES } from '@/lib/countries'
import { detectTimezone, TIMEZONES } from '@/lib/time'
import { schemas } from '@/lib/validation'
import { useVenueStore } from '@/stores/venue'
import { i18n } from '@/i18n'

/** "Create your first venue" (05 §3.1) → then the setup wizard. */
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const venues = useVenueStore()
const first = computed(() => route.query.first === '1')

const tz = detectTimezone()
const day: [string, string][] = [['10:00', '23:00']]
const hours = ref<WorkingHours>({
  mon: day,
  tue: day,
  wed: day,
  thu: day,
  fri: day,
  sat: day,
  sun: day,
})
const form = useForm(
  { name: '', address: '', city: '', country: tz === 'Asia/Dushanbe' ? 'TJ' : 'KZ', timezone: tz },
  schemas.venue,
)
const zones = (TIMEZONES.includes(tz) ? TIMEZONES : [tz, ...TIMEZONES]).map((z) => ({
  value: z,
  label: z,
}))
const countries = COUNTRIES.map((c) => ({ value: c, label: c }))

async function onSubmit(): Promise<void> {
  await form.submit(async (v) => {
    const venue = await venuesApi.create({
      name: String(v.name).trim(),
      address: String(v.address).trim() || null,
      city: String(v.city).trim() || null,
      country: String(v.country),
      timezone: String(v.timezone),
      locale: i18n.global.locale.value as 'ru' | 'tg' | 'en',
      working_hours: hours.value,
    })
    venues.upsert(venue)
    venues.select(venue.id)
    await router.replace(`/venues/${venue.id}/setup`)
  })
}
</script>

<template>
  <section class="mx-auto max-w-2xl animate-rise">
    <h2 class="text-[24px] leading-[32px] font-semibold tracking-[-0.02em]">
      {{ first ? t('venue.firstTitle') : t('venue.create') }}
    </h2>
    <p class="mt-1 text-[var(--muted)]">{{ t('venue.createText') }}</p>

    <form class="mt-6 flex flex-col gap-5" novalidate @submit.prevent="onSubmit">
      <div class="hv-surface flex flex-col gap-4 p-5">
        <Input
          v-model="form.values.name"
          :label="t('venue.name')"
          testid="venue-name"
          :error="form.errors.name"
          autofocus
        />
        <Input
          v-model="form.values.address"
          :label="t('venue.address')"
          :error="form.errors.address"
        />
        <div class="grid gap-4 sm:grid-cols-[1fr_96px]">
          <Input v-model="form.values.city" :label="t('venue.city')" :error="form.errors.city" />
          <Select v-model="form.values.country" :label="t('auth.country')" :options="countries" />
        </div>
        <Select
          v-model="form.values.timezone"
          :label="t('auth.timezone')"
          :options="zones"
          :error="form.errors.timezone"
        />
      </div>
      <div>
        <h3 class="mb-2 font-semibold">{{ t('venue.hours') }}</h3>
        <WorkingHoursEditor v-model="hours" />
      </div>
      <p v-if="form.formError.value" role="alert" class="text-body text-red-600">
        {{ form.formError.value }}
      </p>
      <div class="flex justify-end">
        <Button
          type="submit"
          variant="primary"
          size="lg"
          :loading="form.pending.value"
          data-testid="venue-submit"
        >
          {{ t('venue.createAndSetup') }}
        </Button>
      </div>
    </form>
  </section>
</template>
