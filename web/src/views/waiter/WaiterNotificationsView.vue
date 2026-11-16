<script setup lang="ts">
import { computed, onMounted } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRouter } from 'vue-router'
import Button from '@/components/ui/Button.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import ErrorState from '@/components/ui/ErrorState.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import AlertCard from '@/components/waiter/AlertCard.vue'
import { useWaiterActions } from '@/composables/useWaiterActions'
import { useNotificationsStore } from '@/stores/notifications'

/** Feed of alerts (05 §3.9): open ones on top with the three answers, earlier ones below. */
const { t } = useI18n()
const router = useRouter()
const notifications = useNotificationsStore()
const { answerAlert, busy } = useWaiterActions()

onMounted(() => void notifications.load())

const open = computed(() => notifications.open)
const earlier = computed(() =>
  notifications.alerts.filter((a) => !open.value.includes(a)).slice(0, 30),
)
</script>

<template>
  <div class="flex flex-col gap-4" data-testid="waiter-notifications">
    <header class="flex items-center justify-between">
      <h2 class="text-[20px] font-semibold">{{ t('waiter.notifications') }}</h2>
      <Button
        variant="ghost"
        size="sm"
        icon="refresh"
        :loading="notifications.loading"
        data-testid="waiter-notifications-refresh"
        @click="notifications.load()"
      >
        {{ t('waiter.refresh') }}
      </Button>
    </header>

    <ErrorState v-if="notifications.error && !notifications.loaded" @retry="notifications.load()" />
    <div v-else-if="!notifications.loaded" class="flex flex-col gap-3">
      <Skeleton v-for="i in 3" :key="i" block height="130px" />
    </div>
    <EmptyState
      v-else-if="!notifications.alerts.length"
      :title="t('waiter.noAlertsTitle')"
      :text="t('waiter.noAlertsText')"
      icon="bell"
    />
    <template v-else>
      <section v-if="open.length" class="flex flex-col gap-3" data-testid="waiter-open-alerts">
        <AlertCard
          v-for="a in open"
          :key="a.key"
          :item="a"
          :busy="busy !== null"
          @answer="answerAlert"
          @open="router.push(`/waiter/tables/${$event}`)"
        />
      </section>
      <p
        v-else
        class="rounded-[var(--radius-panel)] bg-status-free/10 px-4 py-3 text-body font-medium text-status-free"
        data-testid="waiter-all-clear"
      >
        {{ t('waiter.allClear') }}
      </p>
      <section v-if="earlier.length" class="flex flex-col gap-3">
        <h3 class="mt-2 font-semibold text-[var(--ink-2)]">{{ t('waiter.earlier') }}</h3>
        <AlertCard
          v-for="a in earlier"
          :key="a.key"
          :item="a"
          @answer="answerAlert"
          @open="router.push(`/waiter/tables/${$event}`)"
        />
      </section>
    </template>
  </div>
</template>
