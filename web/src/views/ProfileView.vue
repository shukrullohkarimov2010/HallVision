<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { z } from 'zod'
import { authApi } from '@/api/auth'
import { toApiError } from '@/api/errors'
import LocaleSwitch from '@/components/LocaleSwitch.vue'
import QrCode from '@/components/QrCode.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Input from '@/components/ui/Input.vue'
import Modal from '@/components/ui/Modal.vue'
import { useForm } from '@/composables/useForm'
import { rules } from '@/lib/validation'
import { useAuthStore } from '@/stores/auth'
import { useUiStore, type Theme } from '@/stores/ui'

const { t } = useI18n()
const auth = useAuthStore()
const ui = useUiStore()

const nameForm = useForm({ name: auth.user?.name ?? '' }, z.object({ name: rules.length(2, 120) }))
const pwForm = useForm(
  { current_password: '', password: '' },
  z.object({ current_password: rules.required(), password: rules.password() }),
)

async function saveName(): Promise<void> {
  await nameForm.submit(async (v) => {
    auth.apply(await authApi.updateMe({ name: String(v.name).trim() }))
    ui.toast(t('common.saved'), 'success')
  })
}
async function savePassword(): Promise<void> {
  await pwForm.submit(async (v) => {
    await authApi.updateMe({
      current_password: String(v.current_password),
      password: String(v.password),
    })
    pwForm.values.current_password = ''
    pwForm.values.password = ''
    ui.toast(t('common.saved'), 'success')
  })
}

// 2FA
const setup = ref<{ secret: string; otpauth_url: string } | null>(null)
const recovery = ref<string[] | null>(null)
const code = ref('')
const codeError = ref('')
const busy = ref(false)
const disableOpen = ref(false)
const disablePassword = ref('')

async function enable2fa(): Promise<void> {
  busy.value = true
  try {
    setup.value = await authApi.enable2fa()
    code.value = ''
  } finally {
    busy.value = false
  }
}
async function confirm2fa(): Promise<void> {
  if (!/^\d{6}$/.test(code.value)) {
    codeError.value = t('validation.code')
    return
  }
  busy.value = true
  codeError.value = ''
  try {
    const res = await authApi.confirm2fa(code.value)
    recovery.value = res.recovery_codes
    setup.value = null
    await auth.fetchMe()
  } catch (e) {
    const err = toApiError(e)
    codeError.value = err.message || t(`errors.${err.code}`)
  } finally {
    busy.value = false
  }
}
async function disable2fa(): Promise<void> {
  busy.value = true
  codeError.value = ''
  try {
    await authApi.disable2fa(disablePassword.value)
    disableOpen.value = false
    disablePassword.value = ''
    await auth.fetchMe()
  } catch (e) {
    const err = toApiError(e)
    codeError.value = err.message || t(`errors.${err.code}`)
  } finally {
    busy.value = false
  }
}

const themes: { value: Theme; label: string }[] = [
  { value: 'system', label: 'common.themeSystem' },
  { value: 'light', label: 'common.themeLight' },
  { value: 'dark', label: 'common.themeDark' },
]
</script>

<template>
  <div class="mx-auto grid max-w-3xl gap-6">
    <section class="hv-surface p-5 sm:p-6">
      <h2 class="text-title font-semibold">{{ t('profile.personal') }}</h2>
      <form
        class="mt-4 flex flex-col gap-4 sm:flex-row sm:items-end"
        novalidate
        @submit.prevent="saveName"
      >
        <div class="flex-1">
          <Input
            v-model="nameForm.values.name"
            :label="t('auth.name')"
            :error="nameForm.errors.name"
          />
        </div>
        <Button type="submit" :loading="nameForm.pending.value">{{ t('common.save') }}</Button>
      </form>
      <p class="mt-3 text-small text-[var(--muted)]">{{ auth.user?.email ?? auth.user?.phone }}</p>
    </section>

    <section class="hv-surface p-5 sm:p-6">
      <h2 class="text-title font-semibold">{{ t('profile.preferences') }}</h2>
      <div class="mt-4 flex flex-col gap-4">
        <div class="flex items-center justify-between gap-4">
          <span>{{ t('common.language') }}</span>
          <LocaleSwitch />
        </div>
        <div class="flex items-center justify-between gap-4">
          <span>{{ t('common.theme') }}</span>
          <div
            class="inline-flex rounded-full border border-[var(--line)] p-0.5"
            role="radiogroup"
            :aria-label="t('common.theme')"
          >
            <button
              v-for="th in themes"
              :key="th.value"
              type="button"
              role="radio"
              :aria-checked="ui.theme === th.value"
              class="rounded-full px-3 py-1 text-small font-medium"
              :class="
                ui.theme === th.value
                  ? 'bg-[var(--ink)] text-[var(--bg)]'
                  : 'text-[var(--muted)] hover:text-[var(--ink)]'
              "
              @click="ui.setTheme(th.value)"
            >
              {{ t(th.label) }}
            </button>
          </div>
        </div>
      </div>
    </section>

    <section class="hv-surface p-5 sm:p-6">
      <h2 class="text-title font-semibold">{{ t('profile.security') }}</h2>
      <form class="mt-4 grid gap-4 sm:grid-cols-2" novalidate @submit.prevent="savePassword">
        <Input
          v-model="pwForm.values.current_password"
          type="password"
          autocomplete="current-password"
          :label="t('profile.currentPassword')"
          :error="pwForm.errors.current_password"
        />
        <Input
          v-model="pwForm.values.password"
          type="password"
          autocomplete="new-password"
          :label="t('auth.passwordNew')"
          :hint="t('auth.passwordHint')"
          :error="pwForm.errors.password"
        />
        <p v-if="pwForm.formError.value" class="text-body text-red-600 sm:col-span-2" role="alert">
          {{ pwForm.formError.value }}
        </p>
        <div class="sm:col-span-2">
          <Button type="submit" :loading="pwForm.pending.value">{{
            t('profile.changePassword')
          }}</Button>
        </div>
      </form>

      <div class="mt-6 border-t border-[var(--line)] pt-5">
        <div class="flex flex-wrap items-center gap-3">
          <h3 class="font-semibold">{{ t('profile.twoFactor') }}</h3>
          <Badge :tone="auth.user?.two_factor_enabled ? 'success' : 'neutral'">
            {{
              auth.user?.two_factor_enabled ? t('profile.twoFactorOn') : t('profile.twoFactorOff')
            }}
          </Badge>
          <div class="ml-auto">
            <Button
              v-if="auth.user?.two_factor_enabled"
              variant="ghost"
              @click="disableOpen = true"
              >{{ t('profile.disable2fa') }}</Button
            >
            <Button
              v-else-if="!setup"
              :loading="busy"
              data-testid="enable-2fa"
              @click="enable2fa"
              >{{ t('profile.enable2fa') }}</Button
            >
          </div>
        </div>
        <div v-if="setup" class="mt-4 flex flex-col gap-4 sm:flex-row">
          <QrCode :value="setup.otpauth_url" :size="168" :label="t('profile.twoFactor')" />
          <div class="flex flex-1 flex-col gap-3">
            <p class="text-body text-[var(--ink-2)]">{{ t('profile.scanQr') }}</p>
            <p class="text-small text-[var(--muted)]">
              {{ t('profile.secret') }}:
              <code class="rounded bg-[var(--surface-2)] px-1.5 py-0.5 break-all">{{
                setup.secret
              }}</code>
            </p>
            <Input
              v-model="code"
              :label="t('auth.twoFactorCode')"
              inputmode="numeric"
              :maxlength="6"
              autocomplete="one-time-code"
              :error="codeError"
            />
            <div>
              <Button variant="primary" :loading="busy" @click="confirm2fa">{{
                t('auth.verify')
              }}</Button>
            </div>
          </div>
        </div>
      </div>
    </section>

    <Modal
      :open="recovery !== null"
      :title="t('profile.recoveryCodes')"
      size="sm"
      @close="recovery = null"
    >
      <p class="text-body text-[var(--ink-2)]">{{ t('profile.recoveryText') }}</p>
      <ul class="mt-4 grid grid-cols-2 gap-2 font-mono text-body">
        <li
          v-for="c in recovery ?? []"
          :key="c"
          class="rounded-lg bg-[var(--surface-2)] px-2 py-1.5 text-center"
        >
          {{ c }}
        </li>
      </ul>
      <template #footer
        ><Button variant="primary" @click="recovery = null">{{
          t('common.done')
        }}</Button></template
      >
    </Modal>

    <Modal
      :open="disableOpen"
      :title="t('profile.disable2fa')"
      size="sm"
      @close="disableOpen = false"
    >
      <Input
        v-model="disablePassword"
        type="password"
        autocomplete="current-password"
        :label="t('profile.currentPassword')"
        :error="codeError"
      />
      <template #footer>
        <Button variant="ghost" @click="disableOpen = false">{{ t('common.cancel') }}</Button>
        <Button variant="danger" :loading="busy" @click="disable2fa">{{
          t('profile.disable2fa')
        }}</Button>
      </template>
    </Modal>
  </div>
</template>
