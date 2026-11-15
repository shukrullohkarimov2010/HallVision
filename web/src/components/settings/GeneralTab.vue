<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError, fieldErrors } from '@/api/errors'
import type { Locale, Venue, WorkingHours } from '@/api/types'
import { venuesApi } from '@/api/venues'
import WorkingHoursEditor from '@/components/WorkingHoursEditor.vue'
import Input from '@/components/ui/Input.vue'
import SaveBar from '@/components/ui/SaveBar.vue'
import Select from '@/components/ui/Select.vue'
import { COUNTRIES } from '@/lib/countries'
import { clone, sameJson } from '@/lib/units'
import { TIMEZONES } from '@/lib/time'
import { useUiStore } from '@/stores/ui'
import { useVenueStore } from '@/stores/venue'

const props = defineProps<{ venue: Venue }>()
const { t } = useI18n()
const ui = useUiStore()
const venues = useVenueStore()

interface Draft {
  name: string
  address: string
  city: string
  country: string
  timezone: string
  locale: Locale
  working_hours: WorkingHours
}
function fromVenue(v: Venue): Draft {
  return {
    name: v.name,
    address: v.address ?? '',
    city: v.city ?? '',
    country: v.country ?? 'KZ',
    timezone: v.timezone,
    locale: v.locale,
    working_hours: clone(v.working_hours),
  }
}

const saved = ref<Draft>(fromVenue(props.venue))
const draft = ref<Draft>(fromVenue(props.venue))
watch(
  () => props.venue,
  (v) => {
    saved.value = fromVenue(v)
    draft.value = fromVenue(v)
  },
)
const errors = ref<Record<string, string>>({})
const saving = ref(false)
const serverError = ref<string | null>(null)
const dirty = computed(() => !sameJson(draft.value, saved.value))

const zoneOptions = computed(() =>
  (TIMEZONES.includes(draft.value.timezone) ? TIMEZONES : [draft.value.timezone, ...TIMEZONES]).map(
    (z) => ({ value: z, label: z }),
  ),
)
const countryOptions = COUNTRIES.map((c) => ({ value: c, label: c }))
const localeOptions = computed(() =>
  (['ru', 'tg', 'en'] as Locale[]).map((l) => ({ value: l, label: t(`lang.${l}`) })),
)

async function save(): Promise<void> {
  if (saving.value) return
  errors.value = {}
  serverError.value = null
  const d = draft.value
  if (d.name.trim().length < 2) {
    errors.value = { name: t('validation.min', { n: 2 }) }
    return
  }
  saving.value = true
  try {
    const venue = await venuesApi.update(props.venue.id, {
      name: d.name.trim(),
      address: d.address.trim() || null,
      city: d.city.trim() || null,
      country: d.country,
      timezone: d.timezone,
      locale: d.locale,
      working_hours: d.working_hours,
    })
    venues.upsert(venue)
    ui.toast(t('common.saved'), 'success')
  } catch (e) {
    const err = toApiError(e)
    errors.value = fieldErrors(err)
    if (!Object.keys(errors.value).length)
      serverError.value = err.message || t('errors.server_error')
  } finally {
    saving.value = false
  }
}
function discard(): void {
  draft.value = clone(saved.value)
  errors.value = {}
}
</script>

<template>
  <div class="flex flex-col gap-5" data-testid="settings-general">
    <section class="hv-surface flex flex-col gap-4 p-5">
      <Input
        v-model="draft.name"
        :label="t('venue.name')"
        :error="errors.name"
        testid="settings-venue-name"
      />
      <Input v-model="draft.address" :label="t('venue.address')" :error="errors.address" />
      <div class="grid gap-4 sm:grid-cols-[1fr_120px]">
        <Input v-model="draft.city" :label="t('venue.city')" :error="errors.city" />
        <Select v-model="draft.country" :label="t('auth.country')" :options="countryOptions" />
      </div>
      <div class="grid gap-4 sm:grid-cols-2">
        <Select
          v-model="draft.timezone"
          :label="t('auth.timezone')"
          :options="zoneOptions"
          :error="errors.timezone"
          testid="settings-timezone"
        />
        <Select
          v-model="draft.locale"
          :label="t('settings.general.locale')"
          :options="localeOptions"
        />
      </div>
    </section>
    <section>
      <h3 class="mb-2 font-semibold">{{ t('venue.hours') }}</h3>
      <WorkingHoursEditor v-model="draft.working_hours" />
    </section>
    <SaveBar :dirty="dirty" :saving="saving" :error="serverError" @save="save" @discard="discard" />
  </div>
</template>
