<script setup lang="ts">
import { useDebounceFn } from '@vueuse/core'
import { computed, onMounted, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import { adminApi, type AdminOrganization } from '@/api/admin'
import { fieldErrors, toApiError } from '@/api/errors'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import Modal from '@/components/ui/Modal.vue'
import PageHeader from '@/components/ui/PageHeader.vue'
import Select from '@/components/ui/Select.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { formatDate } from '@/lib/time'
import { useAuthStore } from '@/stores/auth'
import { useOrgStore } from '@/stores/org'
import { useUiStore } from '@/stores/ui'
import { useVenueStore } from '@/stores/venue'

/** Super admin: organizations (05 §3.12): search, status, plan, trial end, "sign in as". */
const { t, locale } = useI18n()
const router = useRouter()
const auth = useAuthStore()
const ui = useUiStore()

const items = ref<AdminOrganization[]>([])
const total = ref(0)
const loading = ref(true)
const failed = ref(false)
const q = ref('')
const status = ref('')

const STATUSES = ['trial', 'active', 'suspended', 'cancelled'] as const
/** Plan ids of PlanSeeder (starter, pro, network); ids seen in the list win. */
const PLAN_IDS = ref<Record<string, number>>({ starter: 1, pro: 2, network: 3 })

const statusOptions = computed(() => [
  { value: '', label: t('admin.allStatuses') },
  ...STATUSES.map((s) => ({ value: s, label: t(`organization.status.${s}`) })),
])
const planOptions = computed(() => [
  { value: 0, label: t('admin.noPlan') },
  ...Object.entries(PLAN_IDS.value).map(([code, id]) => ({
    value: id,
    label: t(`plan.names.${code}`),
  })),
])

async function load(): Promise<void> {
  loading.value = true
  failed.value = false
  try {
    const res = await adminApi.organizations({
      q: q.value || undefined,
      status: status.value || undefined,
    })
    items.value = res.data
    total.value = res.meta.total
    for (const o of res.data) if (o.plan) PLAN_IDS.value[o.plan.code] = o.plan.id
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)
const search = useDebounceFn(load, 300)
watch(q, () => void search())
watch(status, () => void load())

const tone = (s: string) =>
  s === 'active' ? 'success' : s === 'trial' ? 'info' : s === 'suspended' ? 'warning' : 'danger'

/* ---- edit ---- */
const editing = ref<AdminOrganization | null>(null)
const draft = ref({ status: 'active', plan_id: 0, trial_ends_at: '' })
const editErrors = ref<Record<string, string>>({})
const saving = ref(false)

function openEdit(o: AdminOrganization): void {
  editing.value = o
  draft.value = {
    status: o.status,
    plan_id: o.plan?.id ?? 0,
    trial_ends_at: o.trial_ends_at ? o.trial_ends_at.slice(0, 10) : '',
  }
  editErrors.value = {}
}
async function saveEdit(): Promise<void> {
  const o = editing.value
  if (!o || saving.value) return
  saving.value = true
  editErrors.value = {}
  try {
    const updated = await adminApi.updateOrganization(o.id, {
      status: draft.value.status,
      plan_id: draft.value.plan_id || null,
      trial_ends_at: draft.value.trial_ends_at
        ? new Date(`${draft.value.trial_ends_at}T23:59:59Z`).toISOString()
        : null,
    })
    items.value = items.value.map((x) => (x.id === o.id ? { ...x, ...updated } : x))
    editing.value = null
    ui.toast(t('common.saved'), 'success')
  } catch (e) {
    const err = toApiError(e)
    editErrors.value = fieldErrors(err)
    if (!Object.keys(editErrors.value).length) editErrors.value.status = err.message
  } finally {
    saving.value = false
  }
}

/* ---- impersonate ---- */
const target = ref<AdminOrganization | null>(null)
const userId = ref<string | number>('')
const impBusy = ref(false)
const impError = ref('')

function openImpersonate(o: AdminOrganization): void {
  target.value = o
  userId.value = o.owner?.id ?? ''
  impError.value = ''
}
async function impersonate(): Promise<void> {
  const id = Number(userId.value)
  if (!Number.isInteger(id) || id < 1) {
    impError.value = t('validation.integer')
    return
  }
  impBusy.value = true
  impError.value = ''
  try {
    const res = await adminApi.impersonate(id)
    auth.startImpersonation(res.token, res.expires_at)
    useVenueStore().reset()
    useOrgStore().reset()
    target.value = null
    await router.replace('/')
  } catch (e) {
    const err = toApiError(e)
    impError.value =
      err.status === 404
        ? t('admin.userNotFound')
        : err.status === 403
          ? t('admin.impersonateForbidden')
          : err.message || t('errors.server_error')
  } finally {
    impBusy.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-4" data-testid="admin-organizations">
    <PageHeader :title="t('admin.organizations')" :subtitle="t('admin.orgSubtitle')">
      <p class="tabular text-body text-[var(--muted)]">{{ t('events.total', { n: total }) }}</p>
    </PageHeader>

    <section class="hv-surface flex flex-wrap items-end gap-3 p-3">
      <div class="w-64">
        <Input
          v-model="q"
          :placeholder="t('common.search')"
          :aria-label="t('common.search')"
          testid="admin-org-search"
        />
      </div>
      <Select
        v-model="status"
        :options="statusOptions"
        class="w-48"
        :aria-label="t('admin.status')"
        testid="admin-org-status"
      />
    </section>

    <ErrorState v-if="failed" @retry="load" />
    <div v-else-if="loading && !items.length" class="hv-surface flex flex-col gap-3 p-4">
      <Skeleton v-for="i in 5" :key="i" block height="48px" />
    </div>
    <EmptyState v-else-if="!items.length" :title="t('admin.orgEmpty')" icon="building" />
    <div v-else class="hv-surface overflow-x-auto">
      <table class="w-full min-w-[760px] border-collapse text-left" data-testid="admin-org-table">
        <thead>
          <tr
            class="border-b border-[var(--line)] bg-[var(--surface-2)]/60 text-small text-[var(--muted)]"
          >
            <th class="px-4 py-2 font-medium">{{ t('admin.cols.org') }}</th>
            <th class="px-3 py-2 font-medium">{{ t('admin.status') }}</th>
            <th class="px-3 py-2 font-medium">{{ t('admin.cols.plan') }}</th>
            <th class="px-3 py-2 text-right font-medium">{{ t('organization.usage.venues') }}</th>
            <th class="px-3 py-2 text-right font-medium">{{ t('admin.cols.members') }}</th>
            <th class="px-3 py-2 font-medium">{{ t('admin.cols.trial') }}</th>
            <th class="px-3 py-2" />
          </tr>
        </thead>
        <tbody>
          <tr
            v-for="o in items"
            :key="o.id"
            class="border-b border-[var(--line)] last:border-0"
            :data-testid="`admin-org-${o.id}`"
          >
            <td class="px-4 py-3">
              <p class="font-medium">{{ o.name }}</p>
              <p class="text-small text-[var(--muted)]">{{ o.slug }} · #{{ o.id }}</p>
            </td>
            <td class="px-3 py-3">
              <Badge :tone="tone(o.status)">{{ t(`organization.status.${o.status}`) }}</Badge>
            </td>
            <td class="px-3 py-3">{{ o.plan ? t(`plan.names.${o.plan.code}`) : '—' }}</td>
            <td class="tabular px-3 py-3 text-right">{{ o.venues_count ?? '—' }}</td>
            <td class="tabular px-3 py-3 text-right">{{ o.members_count ?? '—' }}</td>
            <td class="tabular px-3 py-3 text-[var(--ink-2)]">
              {{ o.trial_ends_at ? formatDate(o.trial_ends_at, 'UTC', locale) : '—' }}
            </td>
            <td class="px-3 py-3">
              <div class="flex justify-end gap-1.5">
                <Button size="sm" :data-testid="`admin-org-${o.id}-edit`" @click="openEdit(o)">
                  {{ t('common.edit') }}
                </Button>
                <Button
                  size="sm"
                  icon="user"
                  :data-testid="`admin-org-${o.id}-impersonate`"
                  @click="openImpersonate(o)"
                >
                  {{ t('admin.signInAs') }}
                </Button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <Modal
      :open="editing !== null"
      :title="editing?.name"
      size="sm"
      testid="admin-org-modal"
      @close="editing = null"
    >
      <form class="flex flex-col gap-4" novalidate @submit.prevent="saveEdit">
        <Select
          v-model="draft.status"
          :label="t('admin.status')"
          :options="STATUSES.map((s) => ({ value: s, label: t(`organization.status.${s}`) }))"
          :error="editErrors.status"
          testid="admin-org-edit-status"
        />
        <Select
          v-model="draft.plan_id"
          :label="t('admin.cols.plan')"
          :options="planOptions"
          :error="editErrors.plan_id"
          testid="admin-org-edit-plan"
        />
        <Input
          v-model="draft.trial_ends_at"
          type="date"
          :label="t('admin.cols.trial')"
          :error="editErrors.trial_ends_at"
          testid="admin-org-edit-trial"
        />
        <button type="submit" class="sr-only" tabindex="-1">{{ t('common.save') }}</button>
      </form>
      <template #footer>
        <Button variant="ghost" @click="editing = null">{{ t('common.cancel') }}</Button>
        <Button variant="primary" :loading="saving" data-testid="admin-org-save" @click="saveEdit">
          {{ t('common.save') }}
        </Button>
      </template>
    </Modal>

    <Modal
      :open="target !== null"
      :title="t('admin.signInAsTitle', { name: target?.name ?? '' })"
      size="sm"
      testid="admin-impersonate-modal"
      @close="target = null"
    >
      <div class="flex flex-col gap-4">
        <p class="flex items-start gap-2 text-body text-[var(--ink-2)]">
          <Icon name="info" :size="16" class="mt-0.5 shrink-0" />{{ t('admin.signInAsText') }}
        </p>
        <p v-if="target?.owner" class="font-medium" data-testid="admin-impersonate-owner">
          {{ target.owner.name }}
          <span class="font-normal text-[var(--muted)]">{{ target.owner.email }}</span>
        </p>
        <Input
          v-else
          v-model="userId"
          type="number"
          inputmode="numeric"
          :label="t('admin.userId')"
          :hint="t('admin.userIdHint')"
          :error="impError"
          testid="admin-impersonate-user"
        />
        <p v-if="target?.owner && impError" class="text-small text-red-600" role="alert">
          {{ impError }}
        </p>
      </div>
      <template #footer>
        <Button variant="ghost" @click="target = null">{{ t('common.cancel') }}</Button>
        <Button
          variant="primary"
          :loading="impBusy"
          data-testid="admin-impersonate-go"
          @click="impersonate"
        >
          {{ t('admin.signInAs') }}
        </Button>
      </template>
    </Modal>
  </div>
</template>
