<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { RouterLink, useRouter } from 'vue-router'
import { authApi } from '@/api/auth'
import Button from '@/components/ui/Button.vue'
import Input from '@/components/ui/Input.vue'
import Select from '@/components/ui/Select.vue'
import { useForm } from '@/composables/useForm'
import { COUNTRIES } from '@/lib/countries'
import { detectTimezone, TIMEZONES } from '@/lib/time'
import { passwordStrength, schemas } from '@/lib/validation'
import { useAuthStore } from '@/stores/auth'

const { t } = useI18n()
const auth = useAuthStore()
const router = useRouter()

const tz = detectTimezone()
const form = useForm(
  {
    name: '',
    email: '',
    password: '',
    organization_name: '',
    country: tz === 'Asia/Dushanbe' ? 'TJ' : 'KZ',
    timezone: tz,
  },
  schemas.register,
)
const zones = computed(() => {
  const list = TIMEZONES.includes(tz) ? TIMEZONES : [tz, ...TIMEZONES]
  return list.map((z) => ({ value: z, label: z.replace('_', ' ') }))
})
const countries = computed(() => COUNTRIES.map((c) => ({ value: c, label: c })))
const strength = computed(() => passwordStrength(String(form.values.password)))
const strengthKey = computed(() => ['weak', 'weak', 'fair', 'good', 'strong'][strength.value])

async function onSubmit(): Promise<void> {
  await form.submit(async (v) => {
    const payload = await authApi.register({
      name: String(v.name).trim(),
      email: String(v.email).trim(),
      password: String(v.password),
      organization_name: String(v.organization_name).trim(),
      country: String(v.country),
      timezone: String(v.timezone),
    })
    auth.apply(payload)
    await router.replace({ path: '/venues/new', query: { first: '1' } })
  })
}
</script>

<template>
  <section class="animate-rise">
    <h1 class="text-[26px] leading-[34px] font-semibold tracking-[-0.02em]">
      {{ t('auth.registerTitle') }}
    </h1>
    <p class="mt-1 text-[var(--muted)]">{{ t('auth.registerSubtitle') }}</p>

    <form class="mt-8 flex flex-col gap-4" novalidate @submit.prevent="onSubmit">
      <Input
        v-model="form.values.name"
        :label="t('auth.name')"
        autocomplete="name"
        testid="register-name"
        :error="form.errors.name"
        autofocus
      />
      <Input
        v-model="form.values.email"
        :label="t('auth.emailOnly')"
        type="email"
        autocomplete="email"
        testid="register-email"
        :error="form.errors.email"
      />
      <div>
        <Input
          v-model="form.values.password"
          :label="t('auth.password')"
          type="password"
          autocomplete="new-password"
          testid="register-password"
          :hint="t('auth.passwordHint')"
          :error="form.errors.password"
        />
        <div
          v-if="form.values.password"
          class="mt-2 flex items-center gap-3"
          data-testid="password-strength"
        >
          <div
            class="flex flex-1 gap-1"
            role="meter"
            :aria-valuenow="strength"
            aria-valuemin="0"
            aria-valuemax="4"
            :aria-label="t('auth.strength.label')"
          >
            <span
              v-for="i in 4"
              :key="i"
              class="h-1.5 flex-1 rounded-full transition-colors"
              :class="
                i <= strength
                  ? ['bg-red-500', 'bg-red-500', 'bg-brand', 'bg-blue-500', 'bg-green-500'][
                      strength
                    ]
                  : 'bg-[var(--line)]'
              "
            />
          </div>
          <span class="w-20 text-right text-small text-[var(--muted)]">{{
            t(`auth.strength.${strengthKey}`)
          }}</span>
        </div>
      </div>
      <Input
        v-model="form.values.organization_name"
        :label="t('auth.organizationName')"
        autocomplete="organization"
        testid="register-org"
        :error="form.errors.organization_name"
      />
      <div class="grid grid-cols-[96px_1fr] gap-3">
        <Select
          v-model="form.values.country"
          :label="t('auth.country')"
          :options="countries"
          testid="register-country"
        />
        <Select
          v-model="form.values.timezone"
          :label="t('auth.timezone')"
          :options="zones"
          testid="register-timezone"
          :error="form.errors.timezone"
        />
      </div>
      <p
        v-if="form.formError.value"
        role="alert"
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
        data-testid="register-submit"
      >
        {{ t('auth.createAccount') }}
      </Button>
    </form>
    <p class="mt-8 text-body text-[var(--muted)]">
      {{ t('auth.haveAccount') }}
      <RouterLink
        to="/login"
        class="font-medium text-[var(--ink)] underline-offset-4 hover:underline"
        >{{ t('auth.submit') }}</RouterLink
      >
    </p>
  </section>
</template>
