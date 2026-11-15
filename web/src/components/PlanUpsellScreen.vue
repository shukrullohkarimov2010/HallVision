<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import type { PlanFeature } from '@/api/types'
import Icon from '@/components/ui/Icon.vue'
import { usePermissions } from '@/composables/usePermissions'
import { PLAN_LIMITS, PLAN_ORDER } from '@/lib/plans'
import { useOrgStore } from '@/stores/org'

/** Full-page "available on plan …" screen for routes/sections whose plan feature is off (05 §2). */
const props = defineProps<{ feature: PlanFeature }>()
const { t } = useI18n()
const org = useOrgStore()
const { can } = usePermissions()
const target = computed(() => PLAN_ORDER.find((p) => PLAN_LIMITS[p][props.feature]) ?? 'pro')
</script>

<template>
  <section
    data-testid="plan-upsell"
    class="mx-auto flex max-w-lg flex-col items-center py-16 text-center"
  >
    <span
      class="grid size-14 place-items-center rounded-2xl bg-amber/15 text-amber-600 dark:text-amber"
    >
      <Icon name="lock" :size="26" />
    </span>
    <h2 class="mt-5 text-title font-semibold">
      {{ t('plan.availableOn', { plan: t(`plan.names.${target}`) }) }}
    </h2>
    <p class="mt-2 text-[var(--ink-2)]">{{ t(`plan.feature.${feature}`) }}</p>
    <p class="mt-1 text-body text-[var(--muted)]">
      {{ t('plan.text', { plan: t(`plan.names.${org.planCode}`) }) }}
    </p>
    <RouterLink
      v-if="can('organization.plan')"
      to="/organization"
      class="mt-6 inline-flex h-11 items-center rounded-[var(--radius-control)] bg-amber px-5 font-medium text-slate-950 hover:bg-amber-400"
      data-testid="plan-cta"
    >
      {{ t('plan.cta') }}
    </RouterLink>
  </section>
</template>
