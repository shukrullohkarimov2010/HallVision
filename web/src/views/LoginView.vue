<script setup lang="ts">
import { useI18n } from 'vue-i18n'

const { t } = useI18n()
</script>

<template>
  <main class="mx-auto flex min-h-screen max-w-sm flex-col justify-center gap-4 p-6">
    <h1 class="text-2xl font-semibold" data-testid="login-title">{{ t('auth.login') }}</h1>
    <form class="flex flex-col gap-3" @submit.prevent>
      <input
        type="text"
        :placeholder="t('auth.email')"
        class="rounded-xl border border-slate-300 p-3 dark:border-slate-600 dark:bg-slate-800"
        data-testid="login-input"
      />
      <input
        type="password"
        :placeholder="t('auth.password')"
        class="rounded-xl border border-slate-300 p-3 dark:border-slate-600 dark:bg-slate-800"
        data-testid="password-input"
      />
      <button class="rounded-xl bg-blue-600 p-3 font-medium text-white" data-testid="login-submit">
        {{ t('auth.submit') }}
      </button>
    </form>
  </main>
</template>
