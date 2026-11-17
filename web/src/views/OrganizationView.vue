<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { fieldErrors, toApiError } from '@/api/errors'
import type { Organization, PlanLimits } from '@/api/types'
import { camerasApi, orgApi, tablesApi } from '@/api/venues'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { useVenueTime } from '@/composables/useVenueTime'
import { PLAN_LIMITS, PLAN_ORDER } from '@/lib/plans'
import { useAuthStore } from '@/stores/auth'
import { useOrgStore } from '@/stores/org'
import { useUiStore } from '@/stores/ui'
import { useVenueStore } from '@/stores/venue'

/** Organization, plan, usage and invoices (05 §3.10). No payments in the MVP: plan changes go through a contact link. */
const { t } = useI18n()
const auth = useAuthStore()
const orgStore = useOrgStore()
const venues = useVenueStore()
const ui = useUiStore()
const { date } = useVenueTime()

const org = ref<Organization | null>(null)
const failed = ref(false)
const loading = ref(true)
const usage = ref<{ venues: number; cameras: number; tables: number } | null>(null)
const name = ref('')
const nameError = ref('')
const saving = ref(false)

const CONTACT = import.meta.env.VITE_CONTACT_EMAIL || 'hello@hallvision.app'

const planCode = computed(() => org.value?.plan?.code ?? 'starter')
const limits = computed<PlanLimits>(
  () => org.value?.plan?.limits ?? PLAN_LIMITS[planCode.value] ?? PLAN_LIMITS.starter,
)
const dirty = computed(() => !!org.value && name.value.trim() !== org.value.name)
const trialDays = computed(() => {
  const end = org.value?.trial_ends_at
  if (org.value?.status !== 'trial' || !end) return null
  return Math.max(0, Math.ceil((new Date(end).getTime() - Date.now()) / 86_400_000))
})
const statusTone = computed(() => {
  switch (org.value?.status) {
    case 'active':
      return 'success'
    case 'trial':
      return 'info'
    case 'suspended':
      return 'warning'
    default:
      return 'danger'
  }
})

const meters = computed(() => [
  { key: 'venues', used: usage.value?.venues ?? 0, max: limits.value.max_venues },
  { key: 'cameras', used: usage.value?.cameras ?? 0, max: limits.value.max_cameras },
  { key: 'tables', used: usage.value?.tables ?? 0, max: limits.value.max_tables },
])
function pct(used: number, max: number | null): number {
  return max === null || max === 0 ? 0 : Math.min(100, Math.round((used / max) * 100))
}

async function load(): Promise<void> {
  loading.value = true
  failed.value = false
  try {
    org.value = await orgApi.show()
    name.value = org.value.name
    await venues.load()
    // `usage` is optional in GET /organization; otherwise counted from the venue lists
    if (org.value.usage) usage.value = org.value.usage
    else {
      const per = await Promise.all(
        venues.venues.map(async (v) => ({
          cameras: (await camerasApi.list(v.id)).length,
          tables: (await tablesApi.list(v.id)).length,
        })),
      )
      usage.value = {
        venues: venues.venues.length,
        cameras: per.reduce((a, b) => a + b.cameras, 0),
        tables: per.reduce((a, b) => a + b.tables, 0),
      }
    }
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)

async function saveName(): Promise<void> {
  const v = name.value.trim()
  if (v.length < 2) {
    nameError.value = t('validation.min', { n: 2 })
    return
  }
  nameError.value = ''
  saving.value = true
  try {
    org.value = { ...(org.value as Organization), ...(await orgApi.update({ name: v })) }
    void orgStore.load(true)
    auth.organizations = auth.organizations.map((o) =>
      o.id === org.value?.id ? { ...o, name: v } : o,
    )
    ui.toast(t('common.saved'), 'success')
  } catch (e) {
    const err = toApiError(e)
    nameError.value = fieldErrors(err).name ?? err.message
  } finally {
    saving.value = false
  }
}

function limitText(v: number | null): string {
  return v === null ? t('organization.unlimited') : String(v)
}
const FEATURES = ['clips', 'forecast', 'waiter_kpi', 'ai_reports', 'api_access'] as const
function mailto(plan: string): string {
  const subject = encodeURIComponent(
    t('organization.mailSubject', { plan: t(`plan.names.${plan}`) }),
  )
  const body = encodeURIComponent(
    t('organization.mailBody', { org: org.value?.name ?? '', id: org.value?.id ?? '' }),
  )
  return `mailto:${CONTACT}?subject=${subject}&body=${body}`
}
</script>

<template>
  <div class="mx-auto flex max-w-4xl flex-col gap-6 p-1 sm:p-2" data-testid="organization-view">
    <PageHeader :title="t('organization.title')" :subtitle="t('organization.subtitle')" />

    <ErrorState v-if="failed" @retry="load" />
    <div v-else-if="loading || !org" class="flex flex-col gap-4">
      <Skeleton block height="150px" />
      <Skeleton block height="220px" />
    </div>
    <template v-else>
      <section class="hv-surface p-5">
        <form class="flex flex-wrap items-end gap-3" novalidate @submit.prevent="saveName">
          <div class="min-w-56 flex-1">
            <Input
              v-model="name"
              :label="t('organization.name')"
              :error="nameError"
              testid="organization-name"
            />
          </div>
          <Button
            type="submit"
            variant="primary"
            :disabled="!dirty"
            :loading="saving"
            data-testid="organization-save"
          >
            {{ t('common.save') }}
          </Button>
        </form>
      </section>

      <!-- Current plan and live usage -->
      <section class="hv-surface overflow-hidden" data-testid="organization-plan">
        <header class="flex flex-wrap items-center gap-3 px-5 pt-5">
          <div class="flex-1">
            <p class="text-small text-[var(--muted)]">{{ t('organization.currentPlan') }}</p>
            <p class="text-[26px] leading-8 font-semibold tracking-[-0.02em]">
              {{ t(`plan.names.${planCode}`) }}
            </p>
          </div>
          <Badge :tone="statusTone" data-testid="organization-status">
            {{ t(`organization.status.${org.status}`) }}
          </Badge>
        </header>
        <p v-if="trialDays !== null" class="px-5 pt-2 text-body" data-testid="organization-trial">
          {{ t('organization.trialLeft', { n: trialDays }) }}
          <span class="text-[var(--muted)]"> · {{ date(org.trial_ends_at) }}</span>
        </p>
        <p
          v-else-if="org.status === 'suspended'"
          class="px-5 pt-2 text-body text-amber-800 dark:text-amber-300"
        >
          {{ t('plan.subscriptionText') }}
        </p>

        <div class="mt-5 grid gap-px border-t border-[var(--line)] bg-[var(--line)] sm:grid-cols-3">
          <div
            v-for="m in meters"
            :key="m.key"
            class="bg-[var(--surface)] p-5"
            :data-testid="`organization-usage-${m.key}`"
          >
            <p class="text-small text-[var(--muted)]">{{ t(`organization.usage.${m.key}`) }}</p>
            <p class="tabular mt-1 text-[22px] leading-7 font-semibold">
              {{ m.used }}
              <span class="text-body font-normal text-[var(--muted)]"
                >/ {{ limitText(m.max) }}</span
              >
            </p>
            <div
              class="mt-3 h-1.5 overflow-hidden rounded-full bg-[var(--surface-2)]"
              role="progressbar"
              :aria-valuenow="m.used"
              :aria-valuemax="m.max ?? undefined"
              :aria-label="t(`organization.usage.${m.key}`)"
            >
              <div
                class="h-full rounded-full transition-[width] duration-500"
                :class="pct(m.used, m.max) >= 90 ? 'bg-status-waiting' : 'bg-brand'"
                :style="{ width: m.max === null ? '8%' : `${pct(m.used, m.max)}%` }"
              />
            </div>
          </div>
        </div>
      </section>

      <!-- Plan comparison -->
      <section data-testid="organization-compare">
        <h3 class="mb-3 font-semibold">{{ t('organization.compare') }}</h3>
        <div class="grid gap-3 md:grid-cols-3">
          <article
            v-for="p in PLAN_ORDER"
            :key="p"
            class="hv-surface flex flex-col gap-3 p-5"
            :class="p === planCode ? 'outline-2 -outline-offset-2 outline-amber' : ''"
            :data-testid="`plan-card-${p}`"
          >
            <header class="flex items-center justify-between">
              <h4 class="text-[17px] font-semibold">{{ t(`plan.names.${p}`) }}</h4>
              <Badge v-if="p === planCode" tone="warning">{{ t('organization.yours') }}</Badge>
            </header>
            <dl class="grid grid-cols-[1fr_auto] gap-x-3 gap-y-1.5 text-body">
              <dt class="text-[var(--muted)]">{{ t('organization.usage.venues') }}</dt>
              <dd class="tabular text-right font-medium">
                {{ limitText(PLAN_LIMITS[p].max_venues) }}
              </dd>
              <dt class="text-[var(--muted)]">{{ t('organization.usage.cameras') }}</dt>
              <dd class="tabular text-right font-medium">
                {{ limitText(PLAN_LIMITS[p].max_cameras) }}
              </dd>
              <dt class="text-[var(--muted)]">{{ t('organization.usage.tables') }}</dt>
              <dd class="tabular text-right font-medium">
                {{ limitText(PLAN_LIMITS[p].max_tables) }}
              </dd>
              <dt class="text-[var(--muted)]">{{ t('organization.history') }}</dt>
              <dd class="tabular text-right font-medium">
                {{ t('organization.days', { n: PLAN_LIMITS[p].history_days ?? 0 }) }}
              </dd>
            </dl>
            <ul class="flex flex-col gap-1.5 border-t border-[var(--line)] pt-3">
              <li
                v-for="f in FEATURES"
                :key="f"
                class="flex items-center gap-2"
                :class="PLAN_LIMITS[p][f] ? '' : 'text-[var(--muted)] line-through decoration-1'"
              >
                <Icon
                  :name="PLAN_LIMITS[p][f] ? 'check' : 'x'"
                  :size="15"
                  :class="PLAN_LIMITS[p][f] ? 'text-status-free' : ''"
                />
                {{ t(`plan.feature.${f}`) }}
              </li>
            </ul>
            <a
              v-if="p !== planCode"
              :href="mailto(p)"
              class="mt-auto inline-flex h-10 items-center justify-center rounded-[var(--radius-control)] border border-[var(--line-strong)] font-medium hover:bg-[var(--surface-2)]"
              :data-testid="`plan-contact-${p}`"
            >
              {{ t('plan.contact') }}
            </a>
          </article>
        </div>
      </section>

      <section data-testid="organization-invoices">
        <h3 class="mb-3 font-semibold">{{ t('organization.invoices') }}</h3>
        <div class="hv-surface">
          <EmptyState
            :title="t('organization.invoicesEmptyTitle')"
            :text="t('organization.invoicesEmptyText')"
            icon="calendar"
            testid="invoices-empty"
          />
        </div>
      </section>
    </template>
  </div>
</template>
