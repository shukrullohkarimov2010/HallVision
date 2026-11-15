<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { useRoute, useRouter } from 'vue-router'
import Badge from '@/components/ui/Badge.vue'
import Icon from '@/components/ui/Icon.vue'
import { useAuthStore } from '@/stores/auth'
import { useOrgStore } from '@/stores/org'
import { useVenueStore } from '@/stores/venue'

const { t, te } = useI18n()
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()

async function choose(id: number): Promise<void> {
  auth.selectOrg(id)
  useVenueStore().reset()
  useOrgStore().reset()
  const redirect =
    typeof route.query.redirect === 'string' && route.query.redirect.startsWith('/')
      ? route.query.redirect
      : '/'
  await router.replace(redirect)
}
</script>

<template>
  <section class="animate-rise">
    <h1 class="text-[26px] leading-[34px] font-semibold tracking-[-0.02em]">
      {{ t('auth.chooseOrg') }}
    </h1>
    <p class="mt-1 text-[var(--muted)]">{{ t('auth.chooseOrgText') }}</p>
    <ul class="mt-8 flex flex-col gap-2">
      <li v-for="o in auth.organizations" :key="o.id">
        <button
          type="button"
          :data-testid="`org-${o.id}`"
          class="group flex w-full items-center gap-3 rounded-[var(--radius-panel)] border border-[var(--line)] bg-[var(--surface)] px-4 py-3.5 text-left transition-colors hover:border-[var(--line-strong)]"
          @click="choose(o.id)"
        >
          <span
            class="grid size-10 place-items-center rounded-xl bg-[var(--surface-2)] text-[var(--ink-2)]"
            ><Icon name="building"
          /></span>
          <span class="flex-1">
            <span class="block font-medium">{{ o.name }}</span>
            <Badge class="mt-1">{{
              o.plan && te(`plan.names.${o.plan}`) ? t(`plan.names.${o.plan}`) : o.plan
            }}</Badge>
          </span>
          <Icon
            name="chevronRight"
            class="text-[var(--muted)] transition-transform group-hover:translate-x-0.5"
          />
        </button>
      </li>
    </ul>
  </section>
</template>
