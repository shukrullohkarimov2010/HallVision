<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { toApiError } from '@/api/errors'
import { teamApi, type TeamMember } from '@/api/team'
import type { Role } from '@/api/types'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { useAuthStore } from '@/stores/auth'
import { useUiStore } from '@/stores/ui'
import { useVenueStore } from '@/stores/venue'
import InviteModal from './InviteModal.vue'

const props = defineProps<{ venueId: number }>()
const { t } = useI18n()
const auth = useAuthStore()
const ui = useUiStore()
const venues = useVenueStore()

const members = ref<TeamMember[]>([])
const loading = ref(true)
const failed = ref(false)
const inviteOpen = ref(false)
const removing = ref<TeamMember | null>(null)
const busy = ref(false)
const changingId = ref<number | null>(null)

const isOwner = computed(() => auth.roles.includes('owner'))
const assignable = computed<Role[]>(() =>
  isOwner.value
    ? ['owner', 'manager', 'host', 'waiter', 'installer']
    : ['manager', 'host', 'waiter', 'installer'],
)

async function load(): Promise<void> {
  loading.value = true
  failed.value = false
  try {
    members.value = await teamApi.list(props.venueId)
  } catch {
    failed.value = true
  } finally {
    loading.value = false
  }
}
onMounted(load)

/** Managers cannot touch owners; nobody edits their own membership here (avoids locking oneself out). */
function editable(m: TeamMember): boolean {
  if (m.user.id === auth.user?.id) return false
  return isOwner.value || m.role !== 'owner'
}
function scopeLabel(m: TeamMember): string {
  return m.venue_id === null
    ? t('team.scopeOrg')
    : (venues.byId(m.venue_id)?.name ?? `#${m.venue_id}`)
}
function initials(name: string): string {
  return name
    .split(/\s+/)
    .slice(0, 2)
    .map((p) => p[0]?.toUpperCase() ?? '')
    .join('')
}
const roleOptions = (m: TeamMember) =>
  assignable.value
    .filter((r) => r !== 'owner' || m.venue_id === null)
    .map((r) => ({ value: r, label: t(`team.roles.${r}`) }))

async function setRole(m: TeamMember, role: Role): Promise<void> {
  if (role === m.role) return
  changingId.value = m.id
  try {
    const updated = await teamApi.setRole(m.id, role)
    members.value = members.value.map((x) => (x.id === m.id ? { ...x, ...updated } : x))
    ui.toast(t('team.roleChanged'), 'success')
  } catch (e) {
    const err = toApiError(e)
    ui.toast(
      err.code === 'conflict' ? t('team.lastOwner') : err.message || t('errors.server_error'),
      'error',
    )
    members.value = [...members.value] // re-render the select with the stored role
  } finally {
    changingId.value = null
  }
}

async function remove(): Promise<void> {
  const m = removing.value
  if (!m) return
  busy.value = true
  try {
    await teamApi.remove(m.id)
    members.value = members.value.filter((x) => x.id !== m.id)
    removing.value = null
    ui.toast(t('common.deleted'), 'success')
  } catch (e) {
    const err = toApiError(e)
    removing.value = null
    ui.toast(
      err.code === 'conflict' ? t('team.lastOwner') : err.message || t('errors.server_error'),
      'error',
    )
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <div class="flex flex-col gap-4" data-testid="team-members">
    <div class="flex flex-wrap items-center justify-between gap-3">
      <p class="tabular text-[var(--muted)]">{{ t('team.count', { n: members.length }) }}</p>
      <Button variant="primary" icon="plus" data-testid="team-invite" @click="inviteOpen = true">
        {{ t('team.invite') }}
      </Button>
    </div>

    <ErrorState v-if="failed" @retry="load" />
    <div v-else-if="loading" class="hv-surface flex flex-col gap-3 p-4">
      <Skeleton v-for="i in 4" :key="i" block height="48px" />
    </div>
    <EmptyState
      v-else-if="!members.length"
      :title="t('team.emptyTitle')"
      :text="t('team.emptyText')"
      icon="team"
    />
    <ul v-else class="hv-surface divide-y divide-[var(--line)]">
      <li
        v-for="m in members"
        :key="m.id"
        class="flex flex-wrap items-center gap-x-4 gap-y-2 px-4 py-3"
        :data-testid="`team-member-${m.id}`"
      >
        <span
          class="grid size-10 shrink-0 place-items-center rounded-full bg-[var(--surface-2)] font-semibold text-[var(--ink-2)]"
          aria-hidden="true"
          >{{ initials(m.user.name) }}</span
        >
        <div class="min-w-0 flex-1 basis-48">
          <p class="truncate font-medium">
            {{ m.user.name }}
            <span v-if="m.user.id === auth.user?.id" class="font-normal text-[var(--muted)]"
              >({{ t('team.you') }})</span
            >
          </p>
          <p class="truncate text-small text-[var(--muted)]">
            {{ m.user.email ?? m.user.phone ?? '—' }}
          </p>
        </div>
        <Badge :tone="m.venue_id === null ? 'info' : 'neutral'">{{ scopeLabel(m) }}</Badge>
        <div class="w-40">
          <select
            v-if="editable(m)"
            :value="m.role"
            :disabled="changingId === m.id"
            :aria-label="t('team.role')"
            :data-testid="`team-role-${m.id}`"
            class="h-9 w-full rounded-[var(--radius-control)] border border-[var(--line-strong)] bg-[var(--surface)] px-2.5"
            @change="setRole(m, ($event.target as HTMLSelectElement).value as Role)"
          >
            <option v-for="o in roleOptions(m)" :key="o.value" :value="o.value">
              {{ o.label }}
            </option>
          </select>
          <Badge v-else tone="violet">{{ t(`team.roles.${m.role}`) }}</Badge>
        </div>
        <Button
          v-if="editable(m)"
          variant="ghost"
          size="sm"
          icon="trash"
          :aria-label="t('team.remove')"
          :data-testid="`team-remove-${m.id}`"
          @click="removing = m"
        />
        <span v-else class="w-8" />
      </li>
    </ul>

    <InviteModal
      :open="inviteOpen"
      :venue-id="venueId"
      @close="inviteOpen = false"
      @invited="load"
    />
    <ConfirmDialog
      :open="removing !== null"
      :title="t('team.removeTitle', { name: removing?.user.name ?? '' })"
      :text="t('team.removeText')"
      :confirm-label="t('team.remove')"
      :loading="busy"
      danger
      @cancel="removing = null"
      @confirm="remove"
    />
  </div>
</template>
