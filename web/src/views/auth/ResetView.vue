<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute } from 'vue-router'
import { z } from 'zod'
import { authApi } from '@/api/auth'
import Button from '@/components/ui/Button.vue'
import Input from '@/components/ui/Input.vue'
import { useForm } from '@/composables/useForm'
import { rules } from '@/lib/validation'

const { t } = useI18n()
const route = useRoute()
const done = ref(false)
const q = (k: string) => (typeof route.query[k] === 'string' ? (route.query[k] as string) : '')

const schema = z
  .object({ login: rules.email(), password: rules.password(), password_confirmation: z.string() })
  .refine((v) => v.password === v.password_confirmation, {
    path: ['password_confirmation'],
    message: JSON.stringify({ key: 'validation.match' }),
  })
const form = useForm(
  { login: q('email') || q('login'), password: '', password_confirmation: '' },
  schema,
)

async function onSubmit(): Promise<void> {
  await form.submit(async (v) => {
    await authApi.reset({
      token: q('token'),
      login: String(v.login).trim(),
      password: String(v.password),
      password_confirmation: String(v.password_confirmation),
    })
    done.value = true
  })
}
</script>

<template>
  <section class="animate-rise">
    <h1 class="text-[26px] leading-[34px] font-semibold tracking-[-0.02em]">
      {{ t('auth.reset') }}
    </h1>
    <div v-if="done" role="status" class="mt-8 flex flex-col gap-4">
      <p class="rounded-[var(--radius-panel)] border border-green-500/30 bg-green-500/10 p-4">
        {{ t('auth.resetDone') }}
      </p>
      <RouterLink to="/login" class="font-medium underline-offset-4 hover:underline">{{
        t('auth.toLogin')
      }}</RouterLink>
    </div>
    <form v-else class="mt-8 flex flex-col gap-4" novalidate @submit.prevent="onSubmit">
      <Input
        v-model="form.values.login"
        :label="t('auth.emailOnly')"
        type="email"
        autocomplete="email"
        :error="form.errors.login"
      />
      <Input
        v-model="form.values.password"
        :label="t('auth.passwordNew')"
        type="password"
        autocomplete="new-password"
        :hint="t('auth.passwordHint')"
        :error="form.errors.password"
        autofocus
      />
      <Input
        v-model="form.values.password_confirmation"
        :label="t('auth.passwordConfirm')"
        type="password"
        autocomplete="new-password"
        :error="form.errors.password_confirmation"
      />
      <p v-if="form.formError.value" role="alert" class="text-body text-red-600">
        {{ form.formError.value }}
      </p>
      <Button type="submit" variant="primary" size="lg" block :loading="form.pending.value">{{
        t('common.save')
      }}</Button>
    </form>
  </section>
</template>
