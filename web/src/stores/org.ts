import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import type { Organization, PlanFeature, PlanLimits } from '@/api/types'
import { orgApi } from '@/api/venues'
import { effectivePlan, hasFeature, PLAN_LIMITS } from '@/lib/plans'
import { useAuthStore } from './auth'

/** Current organization, its plan and features. Only owners may read GET /organization; others fall back to the plan code. */
export const useOrgStore = defineStore('org', () => {
  const organization = ref<Organization | null>(null)
  const loading = ref(false)

  const planCode = computed(() => {
    const auth = useAuthStore()
    const ref_ = auth.currentOrg
    return effectivePlan(
      organization.value?.plan?.code ?? ref_?.plan,
      organization.value?.status ?? ref_?.status,
    )
  })

  const limits = computed<PlanLimits>(() => {
    const status = organization.value?.status ?? useAuthStore().currentOrg?.status
    if (status !== 'trial' && organization.value?.plan?.limits)
      return organization.value.plan.limits
    return PLAN_LIMITS[planCode.value] ?? PLAN_LIMITS.starter
  })

  const readOnly = computed(() => {
    const status = organization.value?.status ?? useAuthStore().currentOrg?.status
    return status === 'suspended' || status === 'cancelled'
  })

  function feature(f: PlanFeature): boolean {
    return hasFeature(limits.value, f)
  }

  async function load(force = false): Promise<void> {
    const auth = useAuthStore()
    if (!auth.orgId || (!force && organization.value?.id === auth.orgId)) return
    if (!auth.can('organization.view')) {
      organization.value = null
      return
    }
    loading.value = true
    try {
      organization.value = await orgApi.show()
    } catch {
      organization.value = null
    } finally {
      loading.value = false
    }
  }

  function reset(): void {
    organization.value = null
  }

  return { organization, loading, planCode, limits, readOnly, feature, load, reset }
})
