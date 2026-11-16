<script setup lang="ts">
import { onBeforeUnmount, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterView, useRouter } from 'vue-router'
import PlanUpsellModal from '@/components/PlanUpsellModal.vue'
import ToastHost from '@/components/ui/ToastHost.vue'
import { on } from '@/lib/bus'
import { useAuthStore } from '@/stores/auth'
import { useUiStore } from '@/stores/ui'

const ui = useUiStore()
const auth = useAuthStore()
const router = useRouter()
const { t, te } = useI18n()

const offs: (() => void)[] = []
onMounted(() => {
  ui.applyTheme()
  offs.push(
    on('unauthenticated', async () => {
      // an impersonation session ends after 30 min (03 §9): fall back to the admin's own session
      if (auth.impersonator) {
        await auth.stopImpersonation()
        await router.replace('/admin/organizations')
        return
      }
      auth.clear()
      const current = router.currentRoute.value
      if (!current.meta.guest)
        router.push({ path: '/login', query: { redirect: current.fullPath } })
    }),
    on('plan-limit', (e) => (ui.planError = e)),
    on('forbidden', (e) => {
      // owners / super admins must confirm 2FA after the grace period (backend T49): send them to the setup
      if (e.code === 'two_factor_required') {
        ui.toast(t('errors.two_factor_setup'), 'error')
        if (router.currentRoute.value.path !== '/profile') void router.push('/profile')
        return
      }
      ui.toast(t('toast.forbidden'), 'error')
    }),
    on('rate-limited', () => ui.toast(t('errors.rate_limited'), 'error')),
    on('server-error', ({ error, retry }) =>
      ui.toast(
        error.code === 'network'
          ? t('toast.networkError')
          : te(`errors.${error.code}`)
            ? t(`errors.${error.code}`)
            : t('toast.serverError'),
        'error',
        retry ? { label: t('common.retry'), run: retry } : undefined,
        7000,
      ),
    ),
  )
})
onBeforeUnmount(() => offs.forEach((off) => off()))
</script>

<template>
  <RouterView />
  <ToastHost />
  <PlanUpsellModal />
</template>
