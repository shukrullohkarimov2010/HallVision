<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useOrgStore } from '@/stores/org'
import { useVenueStore } from '@/stores/venue'

const { t, locale } = useI18n()
const auth = useAuthStore()
const router = useRouter()

/** Session end (30 min, 03 §9) in the viewer's own clock: it is the admin's session, not the venue's. */
const until = computed(() => {
  const at = auth.impersonator?.expiresAt
  if (!at) return null
  const d = new Date(at)
  return Number.isNaN(d.getTime())
    ? null
    : new Intl.DateTimeFormat(locale.value === 'tg' ? 'tg-TJ' : locale.value, {
        hour: '2-digit',
        minute: '2-digit',
        hourCycle: 'h23',
      }).format(d)
})

async function stop(): Promise<void> {
  await auth.stopImpersonation()
  useVenueStore().reset()
  useOrgStore().reset()
  await router.replace('/admin/organizations')
}
</script>

<template>
  <div
    v-if="auth.impersonator"
    role="status"
    data-testid="impersonation-banner"
    class="sticky top-0 z-[45] flex flex-wrap items-center justify-center gap-3 bg-amber px-4 py-2 text-body font-medium text-slate-950"
  >
    {{ t('admin.impersonating', { name: auth.user?.name ?? '' }) }}
    <span v-if="until" class="tabular font-normal" data-testid="impersonation-until">
      {{ t('admin.impersonatingUntil', { time: until }) }}
    </span>
    <button
      type="button"
      class="rounded-md bg-slate-950/10 px-2.5 py-1 hover:bg-slate-950/20"
      data-testid="impersonation-stop"
      @click="stop"
    >
      {{ t('admin.stopImpersonation') }}
    </button>
  </div>
</template>
