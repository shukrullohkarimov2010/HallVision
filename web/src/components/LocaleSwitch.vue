<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { authApi } from '@/api/auth'
import { setLocale, SUPPORTED_LOCALES, type Locale } from '@/i18n'
import { useAuthStore } from '@/stores/auth'

/** Compact segmented language switch; persists to the profile when signed in. */
withDefaults(defineProps<{ tone?: 'default' | 'dark' }>(), { tone: 'default' })
const { t, locale } = useI18n()
const auth = useAuthStore()
const current = computed(() => locale.value as Locale)

async function choose(l: Locale): Promise<void> {
  setLocale(l)
  if (auth.user) {
    try {
      auth.apply(await authApi.updateMe({ locale: l }))
    } catch {
      /* the UI language still changes locally */
    }
  }
}
</script>

<template>
  <div
    role="radiogroup"
    :aria-label="t('common.language')"
    class="inline-flex rounded-full border p-0.5 text-small"
    :class="tone === 'dark' ? 'border-white/15' : 'border-[var(--line)] bg-[var(--surface)]'"
  >
    <button
      v-for="l in SUPPORTED_LOCALES"
      :key="l"
      type="button"
      role="radio"
      :aria-checked="current === l"
      :title="t(`lang.${l}`)"
      :data-testid="`locale-${l}`"
      class="rounded-full px-2.5 py-1 font-medium uppercase transition-colors"
      :class="
        current === l
          ? 'bg-[var(--ink)] text-[var(--bg)]'
          : tone === 'dark'
            ? 'text-white/70 hover:text-white'
            : 'text-[var(--muted)] hover:text-[var(--ink)]'
      "
      @click="choose(l)"
    >
      {{ l }}
    </button>
  </div>
</template>
