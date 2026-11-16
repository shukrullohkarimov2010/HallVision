import { computed, toValue, type MaybeRefOrGetter } from 'vue'
import { useI18n } from 'vue-i18n'
import { formatDate, formatDateTime, formatTime } from '@/lib/time'
import { useVenueStore } from '@/stores/venue'

/** Formatters bound to the venue time zone and the UI locale. */
export function useVenueTime(tz?: MaybeRefOrGetter<string | null | undefined>) {
  const { locale } = useI18n()
  const venues = useVenueStore()
  const zone = computed(() => toValue(tz) || venues.timezone)
  return {
    zone,
    time: (iso: string | null | undefined, seconds = false) =>
      formatTime(iso, zone.value, locale.value, seconds),
    dateTime: (iso: string | null | undefined) => formatDateTime(iso, zone.value, locale.value),
    date: (iso: string | null | undefined) => formatDate(iso, zone.value, locale.value),
  }
}
