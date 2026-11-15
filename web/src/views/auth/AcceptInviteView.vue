<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import { z } from 'zod'
import { authApi } from '@/api/auth'
import type { Invitation } from '@/api/types'
import Button from '@/components/ui/Button.vue'
import Input from '@/components/ui/Input.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import { useForm } from '@/composables/useForm'
import { rules } from '@/lib/validation'
import { useAuthStore } from '@/stores/auth'

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const token = typeof route.query.token === 'string' ? route.query.token : ''
const invitation = ref<Invitation | null>(null)
const state = ref<'loading' | 'ready' | 'invalid'>('loading')

const form = useForm(
  { name: '', password: '' },
  z.object({
    name: rules.length(2, 120),
    password: z.string().min(1, JSON.stringify({ key: 'validation.required' })),
  }),
)

onMounted(async () => {
  if (!token) {
    state.value = 'invalid'
    return
  }
  try {
    invitation.value = await authApi.invitation(token)
    state.value = 'ready'
  } catch {
    state.value = 'invalid'
  }
})

async function onSubmit(): Promise<void> {
  await form.submit(async (v) => {
    auth.clear()
    auth.apply(
      await authApi.acceptInvitation(token, {
        name: String(v.name).trim(),
        password: String(v.password),
      }),
    )
    if (invitation.value?.organization) auth.selectOrg(invitation.value.organization.id)
    await router.replace('/')
  })
}
</script>

<template>
  <section class="animate-rise">
    <h1 class="text-[26px] leading-[34px] font-semibold tracking-[-0.02em]">
      {{ t('auth.acceptInvite') }}
    </h1>
    <div v-if="state === 'loading'" class="mt-8"><Skeleton :lines="3" /></div>
    <p
      v-else-if="state === 'invalid'"
      role="alert"
      class="mt-8 rounded-[var(--radius-panel)] border border-red-500/30 bg-red-500/10 p-4"
    >
      {{ t('auth.inviteInvalid') }}
    </p>
    <template v-else-if="invitation">
      <div
        class="mt-6 rounded-[var(--radius-panel)] border border-[var(--line)] bg-[var(--surface)] p-4"
        data-testid="invite-info"
      >
        <p>
          {{
            t('auth.inviteText', {
              org: invitation.organization?.name ?? '',
              role: t(`team.roles.${invitation.role}`),
            })
          }}
        </p>
        <p v-if="invitation.venue" class="mt-1 text-small text-[var(--muted)]">
          {{ t('auth.inviteVenue', { venue: invitation.venue.name }) }}
        </p>
      </div>
      <p v-if="invitation.status === 'expired'" role="alert" class="mt-6 text-red-600">
        {{ t('auth.inviteExpired') }}
      </p>
      <div v-else-if="invitation.status === 'accepted'" class="mt-6 flex flex-col gap-3">
        <p>{{ t('auth.inviteAccepted') }}</p>
        <RouterLink to="/login" class="font-medium underline-offset-4 hover:underline">{{
          t('auth.toLogin')
        }}</RouterLink>
      </div>
      <form v-else class="mt-6 flex flex-col gap-4" novalidate @submit.prevent="onSubmit">
        <Input
          v-model="form.values.name"
          :label="t('auth.name')"
          autocomplete="name"
          testid="invite-name"
          :error="form.errors.name"
          autofocus
        />
        <Input
          v-model="form.values.password"
          :label="t('auth.password')"
          type="password"
          autocomplete="new-password"
          testid="invite-password"
          :hint="t('auth.inviteExisting')"
          :error="form.errors.password"
        />
        <p v-if="form.formError.value" role="alert" class="text-body text-red-600">
          {{ form.formError.value }}
        </p>
        <Button
          type="submit"
          variant="primary"
          size="lg"
          block
          :loading="form.pending.value"
          data-testid="invite-submit"
        >
          {{ t('auth.acceptInvite') }}
        </Button>
      </form>
    </template>
  </section>
</template>
