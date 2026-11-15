<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'
import { useOrgStore } from '@/stores/org'
import { useVenueStore } from '@/stores/venue'

const { t } = useI18n()
const auth = useAuthStore()
const router = useRouter()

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
