<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import Modal from '@/components/ui/Modal.vue'
import { usePermissions } from '@/composables/usePermissions'
import { useOrgStore } from '@/stores/org'
import { useUiStore } from '@/stores/ui'

/** Global 402 `plan_limit_reached` handler (05 §7). */
const ui = useUiStore()
const org = useOrgStore()
const router = useRouter()
const { t, te } = useI18n()
const { can } = usePermissions()

const details = computed(() => ui.planError?.details ?? {})
const isLimit = computed(() => details.value.limit !== undefined)
const isSubscription = computed(() => details.value.reason === 'subscription')
const feature = computed(() =>
  typeof details.value.feature === 'string' ? details.value.feature : null,
)
const planName = computed(() =>
  te(`plan.names.${org.planCode}`) ? t(`plan.names.${org.planCode}`) : org.planCode,
)

function toPlans(): void {
  ui.planError = null
  router.push('/organization')
}
</script>

<template>
  <Modal :open="ui.planError !== null" size="sm" testid="plan-modal" @close="ui.planError = null">
    <div class="flex flex-col items-start gap-3">
      <span
        class="grid size-11 place-items-center rounded-xl bg-brand/15 text-amber-600 dark:text-brand"
      >
        <Icon name="sparkles" :size="22" />
      </span>
      <h2 class="text-title font-semibold">
        {{ isLimit ? t('plan.limitTitle') : t('plan.title') }}
      </h2>
      <p class="text-body text-[var(--ink-2)]">
        <template v-if="isSubscription">{{ t('plan.subscriptionText') }}</template>
        <template v-else-if="isLimit">
          {{ t('plan.limitText', { current: details.current, limit: details.limit }) }}
        </template>
        <template v-else>{{ t('plan.text', { plan: planName }) }}</template>
      </p>
      <p v-if="feature && te(`plan.feature.${feature}`)" class="text-body font-medium">
        {{ t(`plan.feature.${feature}`) }}
      </p>
    </div>
    <template #footer>
      <Button variant="ghost" @click="ui.planError = null">{{ t('common.close') }}</Button>
      <Button
        v-if="can('organization.plan')"
        variant="primary"
        data-testid="plan-cta"
        @click="toPlans"
      >
        {{ t('plan.cta') }}
      </Button>
    </template>
  </Modal>
</template>
