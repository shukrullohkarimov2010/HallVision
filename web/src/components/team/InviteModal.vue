<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { fieldErrors, toApiError } from '@/api/errors'
import { teamApi } from '@/api/team'
import type { Invitation, Role } from '@/api/types'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import Input from '@/components/ui/Input.vue'
import Modal from '@/components/ui/Modal.vue'
import Select from '@/components/ui/Select.vue'
import { useAuthStore } from '@/stores/auth'
import { useUiStore } from '@/stores/ui'
import { useVenueStore } from '@/stores/venue'

const props = defineProps<{ open: boolean; venueId: number }>()
const emit = defineEmits<{ close: []; invited: [Invitation] }>()
const { t } = useI18n()
const auth = useAuthStore()
const ui = useUiStore()
const venues = useVenueStore()

const isOwner = computed(() => auth.roles.includes('owner'))
/** Owner may invite any role (owner only organization-wide); a manager only roles up to manager, in own scope (T10). */
const roleOptions = computed(() =>
  (['owner', 'manager', 'host', 'waiter', 'installer'] as Role[])
    .filter((r) => isOwner.value || r !== 'owner')
    .map((r) => ({ value: r, label: t(`team.roles.${r}`) })),
)

const via = ref<'email' | 'phone'>('email')
const contact = ref('')
const role = ref<Role>('waiter')
const scope = ref<'venue' | 'org'>('venue')
const errors = ref<Record<string, string>>({})
const formError = ref<string | null>(null)
const busy = ref(false)
const created = ref<Invitation | null>(null)

watch(
  () => props.open,
  (o) => {
    if (!o) return
    via.value = 'email'
    contact.value = ''
    role.value = 'waiter'
    scope.value = 'venue'
    errors.value = {}
    formError.value = null
    created.value = null
  },
)
watch(role, (r) => {
  if (r === 'owner') scope.value = 'org'
})

const scopeOptions = computed(() => [
  { value: 'venue', label: venues.byId(props.venueId)?.name ?? t('team.scopeVenue') },
  ...(isOwner.value ? [{ value: 'org', label: t('team.scopeOrg') }] : []),
])

async function submit(): Promise<void> {
  if (busy.value) return
  errors.value = {}
  formError.value = null
  const value = contact.value.trim()
  if (!value) {
    errors.value[via.value] = t('validation.required')
    return
  }
  if (via.value === 'email' && !/^\S+@\S+\.\S+$/.test(value)) {
    errors.value.email = t('validation.email')
    return
  }
  busy.value = true
  try {
    const inv = await teamApi.invite({
      venue_id: scope.value === 'org' ? null : props.venueId,
      [via.value]: value,
      role: role.value,
    })
    emit('invited', inv)
    if (inv.accept_url) created.value = inv
    else {
      ui.toast(t('team.invited', { to: value }), 'success')
      emit('close')
    }
  } catch (e) {
    const err = toApiError(e)
    errors.value = fieldErrors(err)
    if (!Object.keys(errors.value).length) formError.value = err.message || t('errors.server_error')
  } finally {
    busy.value = false
  }
}

async function copyLink(): Promise<void> {
  if (!created.value?.accept_url) return
  try {
    await navigator.clipboard.writeText(created.value.accept_url)
    ui.toast(t('common.copied'), 'success')
  } catch {
    /* clipboard unavailable: the link stays visible for manual copy */
  }
}
</script>

<template>
  <Modal
    :open="open"
    :title="t('team.inviteTitle')"
    size="md"
    testid="invite-modal"
    @close="emit('close')"
  >
    <div v-if="created" class="flex flex-col gap-3" data-testid="invite-link-box">
      <p class="text-body text-[var(--ink-2)]">{{ t('team.phoneLinkText') }}</p>
      <code
        class="block rounded-lg bg-[var(--surface-2)] px-3 py-2 text-small break-all"
        data-testid="invite-link"
        >{{ created.accept_url }}</code
      >
      <div>
        <Button icon="copy" @click="copyLink">{{ t('common.copy') }}</Button>
      </div>
    </div>
    <form v-else class="flex flex-col gap-4" novalidate @submit.prevent="submit">
      <div
        class="grid grid-cols-2 gap-1 rounded-[var(--radius-control)] bg-[var(--surface-2)] p-1"
        role="group"
        :aria-label="t('team.inviteVia')"
      >
        <button
          v-for="v in ['email', 'phone'] as const"
          :key="v"
          type="button"
          :aria-pressed="via === v"
          :data-testid="`invite-via-${v}`"
          class="h-9 rounded-lg font-medium transition-colors"
          :class="via === v ? 'bg-[var(--surface)] shadow-sm' : 'text-[var(--muted)]'"
          @click="((via = v), (contact = ''), (errors = {}))"
        >
          {{ t(`team.via.${v}`) }}
        </button>
      </div>
      <Input
        v-model="contact"
        :type="via === 'email' ? 'email' : 'tel'"
        :inputmode="via === 'email' ? 'email' : 'tel'"
        :label="t(`team.via.${via}`)"
        :placeholder="via === 'email' ? 'name@restaurant.kz' : '+7 700 000 00 00'"
        :error="errors[via]"
        autocomplete="off"
        testid="invite-contact"
      />
      <div class="grid gap-4 sm:grid-cols-2">
        <Select
          v-model="role"
          :label="t('team.role')"
          :options="roleOptions"
          :error="errors.role"
          testid="invite-role"
        />
        <Select
          v-model="scope"
          :label="t('team.scope')"
          :options="scopeOptions"
          :disabled="role === 'owner' || scopeOptions.length < 2"
          testid="invite-scope"
        />
      </div>
      <p class="flex items-start gap-2 text-small text-[var(--muted)]">
        <Icon name="info" :size="16" class="mt-0.5" />{{ t(`team.roleHint.${role}`) }}
      </p>
      <p v-if="formError" role="alert" class="text-body text-red-600">{{ formError }}</p>
      <button type="submit" class="sr-only" tabindex="-1">{{ t('team.invite') }}</button>
    </form>
    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{
        created ? t('common.done') : t('common.cancel')
      }}</Button>
      <Button
        v-if="!created"
        variant="primary"
        :loading="busy"
        data-testid="invite-submit"
        @click="submit"
      >
        {{ t('team.invite') }}
      </Button>
    </template>
  </Modal>
</template>
