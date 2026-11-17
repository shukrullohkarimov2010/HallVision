<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import Button from '@/components/ui/Button.vue'
import Icon from '@/components/ui/Icon.vue'
import Modal from '@/components/ui/Modal.vue'
import { isNative } from '@/mobile/platform'
import { enableWebPush, pushPermission, pushSupported } from '@/lib/push'
import { useUiStore } from '@/stores/ui'

/**
 * "Enable notifications" window after the first login (05 §3.9): a plain explanation first, the browser's own
 * permission dialog only after the waiter agrees. Already granted → the subscription is quietly refreshed.
 */
const SEEN_KEY = 'hv_push_prompt'
const { t } = useI18n()
const ui = useUiStore()
const open = ref(false)
const busy = ref(false)

function seen(): boolean {
  try {
    return localStorage.getItem(SEEN_KEY) === '1'
  } catch {
    return false
  }
}
function markSeen(): void {
  try {
    localStorage.setItem(SEEN_KEY, '1')
  } catch {
    /* ignore */
  }
}

onMounted(() => {
  if (isNative() || !pushSupported()) return
  const perm = pushPermission()
  if (perm === 'granted') void enableWebPush()
  else if (perm === 'default' && !seen()) open.value = true
})

async function enable(): Promise<void> {
  busy.value = true
  const res = await enableWebPush()
  busy.value = false
  markSeen()
  open.value = false
  if (res === 'enabled') ui.toast(t('waiter.push.enabled'), 'success')
  else if (res === 'denied') ui.toast(t('waiter.push.denied'), 'info')
  else if (res === 'no_key') ui.toast(t('waiter.push.noKey'), 'info')
  else if (res !== 'unsupported') ui.toast(t('waiter.push.failed'), 'error')
}
function later(): void {
  markSeen()
  open.value = false
}
</script>

<template>
  <Modal :open="open" size="sm" testid="push-prompt" @close="later">
    <div class="flex flex-col items-center gap-3 pt-2 text-center">
      <span class="grid size-16 place-items-center rounded-2xl bg-brand/15 text-amber-600">
        <Icon name="bell" :size="30" />
      </span>
      <h3 class="text-title font-semibold">{{ t('waiter.push.title') }}</h3>
      <p class="text-body text-[var(--ink-2)]">{{ t('waiter.push.text') }}</p>
    </div>
    <template #footer>
      <Button variant="ghost" data-testid="push-later" @click="later">{{
        t('waiter.push.later')
      }}</Button>
      <Button variant="primary" :loading="busy" data-testid="push-enable" @click="enable">{{
        t('waiter.push.enable')
      }}</Button>
    </template>
  </Modal>
</template>
