<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink } from 'vue-router'
import { z } from 'zod'
import { authApi } from '@/api/auth'
import Button from '@/components/ui/Button.vue'
import Input from '@/components/ui/Input.vue'
import { useForm } from '@/composables/useForm'
import { rules } from '@/lib/validation'

const { t } = useI18n()
const sent = ref(false)
const form = useForm({ login: '' }, z.object({ login: rules.email() }))

async function onSubmit(): Promise<void> {
  await form.submit(async (v) => {
    await authApi.forgot(String(v.login).trim())
    sent.value = true
  })
}
</script>

<template>
  <section class="animate-rise">
    <h1 class="text-[26px] leading-[34px] font-semibold tracking-[-0.02em]">
      {{ t('auth.forgot') }}
    </h1>
    <p class="mt-1 text-[var(--muted)]">{{ t('auth.forgotText') }}</p>
    <div
      v-if="sent"
      role="status"
      data-testid="forgot-sent"
      class="mt-8 rounded-[var(--radius-panel)] border border-green-500/30 bg-green-500/10 p-4"
    >
      {{ t('auth.forgotSent') }}
    </div>
    <form v-else class="mt-8 flex flex-col gap-4" novalidate @submit.prevent="onSubmit">
      <Input
        v-model="form.values.login"
        :label="t('auth.emailOnly')"
        type="email"
        autocomplete="email"
        testid="forgot-email"
        :error="form.errors.login"
        autofocus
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
        data-testid="forgot-submit"
      >
        {{ t('auth.sendLink') }}
      </Button>
    </form>
    <RouterLink
      to="/login"
      class="mt-8 inline-block text-body text-[var(--muted)] hover:text-[var(--ink)] hover:underline"
    >
      {{ t('auth.toLogin') }}
    </RouterLink>
  </section>
</template>
