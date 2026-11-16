import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import type { ApiError } from '@/api/errors'
import type { AckAction, Table } from '@/api/types'
import { useNotificationsStore, type AlertItem } from '@/stores/notifications'
import { useOutboxStore } from '@/stores/outbox'
import { useUiStore } from '@/stores/ui'

/** Table and alert actions of the waiter with consistent feedback: toast, haptics, offline queue wording. */
export function useWaiterActions(reload?: () => unknown) {
  const { t, te } = useI18n()
  const ui = useUiStore()
  const outbox = useOutboxStore()
  const notifications = useNotificationsStore()
  const busy = ref<string | null>(null)

  function buzz(): void {
    if (typeof navigator !== 'undefined' && typeof navigator.vibrate === 'function')
      navigator.vibrate(30)
  }

  function fail(e: unknown): void {
    const err = e as ApiError
    if (err.status === 409 || err.status === 422) {
      ui.toast(t('waiter.stale'), 'info')
      void reload?.()
      return
    }
    ui.toast(
      err.status === 403
        ? t('toast.forbidden')
        : te(`errors.${err.code}`)
          ? t(`errors.${err.code}`)
          : t('toast.serverError'),
      'error',
    )
  }

  async function actOnTable(table: Table, kind: 'service_started' | 'cleaned'): Promise<void> {
    if (busy.value) return
    busy.value = `table:${table.id}`
    try {
      const res = await outbox.perform({ kind, tableId: table.id })
      buzz()
      ui.toast(
        res === 'queued'
          ? t('waiter.queued')
          : t(kind === 'service_started' ? 'waiter.done.serviceStarted' : 'waiter.done.cleaned', {
              table: table.number,
            }),
        res === 'queued' ? 'info' : 'success',
      )
    } catch (e) {
      fail(e)
    } finally {
      busy.value = null
    }
  }

  async function answerAlert(item: AlertItem, action: AckAction): Promise<void> {
    if (busy.value) return
    busy.value = `alert:${item.key}`
    try {
      const res = await notifications.answer(item, action)
      buzz()
      ui.toast(
        res === 'queued'
          ? t('waiter.queued')
          : res === 'already'
            ? t('waiter.alreadyAnswered')
            : t(`waiter.ack.${action}`),
        res === 'queued' ? 'info' : 'success',
      )
      if (action === 'accepted') void reload?.()
    } catch (e) {
      fail(e)
    } finally {
      busy.value = null
    }
  }

  return { busy, actOnTable, answerAlert }
}
