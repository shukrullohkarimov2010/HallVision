<script setup lang="ts">
import { nextTick, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRoute, useRouter } from 'vue-router'
import Button from '@/components/ui/Button.vue'
import Input from '@/components/ui/Input.vue'
import { useForm } from '@/composables/useForm'
import { schemas } from '@/lib/validation'
import { useAuthStore } from '@/stores/auth'
import { z } from 'zod'

const { t } = useI18n()
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()

const challenge = ref<string | null>(null)
const recovery = ref(false)
const codeInput = ref<InstanceType<typeof Input> | null>(null)

const form = useForm({ login: '', password: '' }, schemas.login)
const twoFa = useForm(
  { code: '' },
  z.object({
    code: z
      .string()
      .trim()
      .min(1, JSON.stringify({ key: 'validation.required' })),
  }),
)

async function proceed(): Promise<void> {
  const redirect =
    typeof route.query.redirect === 'string' && route.query.redirect.startsWith('/')
      ? route.query.redirect
      : '/'
  if (auth.needsOrgChoice) await router.replace({ path: '/select-org', query: { redirect } })
  else await router.replace(redirect)
}

async function onLogin(): Promise<void> {
  await form.submit(async (v) => {
    const id = await auth.login(String(v.login).trim(), String(v.password))
    if (id) {
      challenge.value = id
      await nextTick()
      ;(codeInput.value?.$el as HTMLElement | undefined)?.querySelector('input')?.focus()
      return
    }
    await proceed()
  })
}

async function onVerify(): Promise<void> {
  if (!challenge.value) return
  await twoFa.submit(async (v) => {
    await auth.verifyTwoFactor(challenge.value as string, String(v.code).replace(/\s+/g, ''))
    await proceed()
  })
}

function toggleRecovery(): void {
  recovery.value = !recovery.value
  twoFa.values.code = ''
}

function onCodeInput(): void {
  if (!recovery.value && /^\d{6}$/.test(String(twoFa.values.code))) void onVerify()
}
</script>

<template>
  <section v-if="!challenge" class="animate-rise">
    <h1 class="text-[26px] leading-[34px] font-semibold tracking-[-0.02em]">
      {{ t('auth.loginTitle') }}
    </h1>
    <p class="mt-1 text-[var(--muted)]">{{ t('app.tagline') }}</p>

    <form class="mt-8 flex flex-col gap-4" novalidate @submit.prevent="onLogin">
      <Input
        v-model="form.values.login"
        :label="t('auth.email')"
        autocomplete="username"
        inputmode="email"
        testid="login-email"
        :error="form.errors.login"
        autofocus
      />
      <Input
        v-model="form.values.password"
        :label="t('auth.password')"
        type="password"
        autocomplete="current-password"
        testid="login-password"
        :error="form.errors.password"
      />
      <div class="-mt-1 flex justify-end">
        <RouterLink
          to="/forgot"
          class="text-small text-[var(--muted)] hover:text-[var(--ink)] hover:underline"
        >
          {{ t('auth.forgotLink') }}
        </RouterLink>
      </div>
      <p
        v-if="form.formError.value"
        role="alert"
        data-testid="login-error"
        class="rounded-lg bg-red-500/10 px-3 py-2 text-body text-red-700 dark:text-red-300"
      >
        {{ form.formError.value }}
      </p>
      <Button
        type="submit"
        variant="primary"
        size="lg"
        block
        :loading="form.pending.value"
        data-testid="login-submit"
      >
        {{ t('auth.submit') }}
      </Button>
    </form>

    <p class="mt-8 text-body text-[var(--muted)]">
      {{ t('auth.noAccount') }}
      <RouterLink
        to="/register"
        class="font-medium text-[var(--ink)] underline-offset-4 hover:underline"
        data-testid="to-register"
      >
        {{ t('auth.createAccount') }}
      </RouterLink>
    </p>
  </section>

  <section v-else class="animate-rise" data-testid="two-factor">
    <h1 class="text-[26px] leading-[34px] font-semibold tracking-[-0.02em]">
      {{ t('auth.twoFactorTitle') }}
    </h1>
    <p class="mt-1 text-[var(--muted)]">
      {{ recovery ? t('auth.recoveryCode') : t('auth.twoFactorText') }}
    </p>
    <form class="mt-8 flex flex-col gap-4" novalidate @submit.prevent="onVerify">
      <Input
        ref="codeInput"
        v-model="twoFa.values.code"
        :label="recovery ? t('auth.recoveryCode') : t('auth.twoFactorCode')"
        :inputmode="recovery ? 'text' : 'numeric'"
        autocomplete="one-time-code"
        :maxlength="recovery ? 32 : 6"
        testid="login-2fa-code"
        :error="twoFa.errors.code"
        autofocus
        @input="onCodeInput"
      />
      <p
        v-if="twoFa.formError.value"
        role="alert"
        class="rounded-lg bg-red-500/10 px-3 py-2 text-body text-red-700 dark:text-red-300"
      >
        {{ twoFa.formError.value }}
      </p>
      <Button
        type="submit"
        variant="primary"
        size="lg"
        block
        :loading="twoFa.pending.value"
        data-testid="login-2fa-submit"
      >
        {{ t('auth.verify') }}
      </Button>
      <Button variant="quiet" @click="toggleRecovery">
        {{ recovery ? t('auth.useTotp') : t('auth.useRecovery') }}
      </Button>
    </form>
  </section>
</template>
