import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import type { ApiError } from '@/api/errors'
import type { AckAction, AppNotification } from '@/api/types'
import { notificationsApi } from '@/api/waiter'
import { useOutboxStore } from './outbox'

/** One alert as the waiter sees it: all repeats of `data.alert_id` collapse into the newest row. */
export interface AlertItem {
  key: string
  latest: AppNotification
  /** Row the waiter answered (any repeat of the alert), if any. */
  answered: AppNotification | null
  resolved: boolean
}

function groupKey(n: AppNotification): string {
  return String(n.data?.alert_id ?? n.id)
}

/** Collapses repeats of one alert into a single item (newest row wins); input order is newest first. */
export function groupAlerts(rows: AppNotification[]): AlertItem[] {
  const byKey = new Map<string, AppNotification[]>()
  for (const r of rows) byKey.set(groupKey(r), [...(byKey.get(groupKey(r)) ?? []), r])
  const out: AlertItem[] = []
  for (const [key, group] of byKey) {
    const sorted = [...group].sort(
      (a, b) =>
        (b.sent_at ?? '').localeCompare(a.sent_at ?? '') ||
        b.repeat_no - a.repeat_no ||
        b.id.localeCompare(a.id),
    )
    out.push({
      key,
      latest: sorted[0],
      answered: sorted.find((r) => r.acknowledged_at) ?? null,
      resolved: sorted.some((r) => Boolean(r.data?.resolved_at)),
    })
  }
  return out.sort((a, b) => (b.latest.sent_at ?? '').localeCompare(a.latest.sent_at ?? ''))
}

export const useNotificationsStore = defineStore('notifications', () => {
  const rows = ref<AppNotification[]>([])
  const loaded = ref(false)
  const loading = ref(false)
  const error = ref(false)
  const outbox = useOutboxStore()

  const alerts = computed(() => groupAlerts(rows.value))
  /** Open alerts that still need the waiter: not answered, not resolved (table moved on). */
  const open = computed(() =>
    alerts.value.filter((a) => !a.answered && !a.resolved && !outbox.hasPendingAck(a.latest.id)),
  )
  const unreadCount = computed(() => open.value.length)

  async function load(): Promise<void> {
    loading.value = !loaded.value
    try {
      const res = await notificationsApi.list({ per_page: 50 })
      rows.value = res.data
      loaded.value = true
      error.value = false
    } catch {
      error.value = true
    } finally {
      loading.value = false
    }
  }

  /** `NotificationCreated` from the socket: false when the row is already known. */
  function receive(n: AppNotification): boolean {
    if (rows.value.some((r) => r.id === n.id)) return false
    rows.value = [n, ...rows.value]
    return true
  }

  /** Marks every row of the alert answered locally (the server records the one row that was acknowledged). */
  function markAnswered(item: AlertItem, action: AckAction): void {
    const at = new Date().toISOString()
    rows.value = rows.value.map((r) =>
      groupKey(r) === item.key && !r.acknowledged_at
        ? { ...r, acknowledged_at: at, ack_action: action }
        : r,
    )
  }

  /**
   * Answers an alert: "accepted" / "on_my_way" / "false_alarm" (03 §7). Offline, the answer is queued and the
   * card shows "waiting to be sent". A second answer from another device (409) is treated as done.
   */
  async function answer(
    item: AlertItem,
    action: AckAction,
  ): Promise<'sent' | 'queued' | 'already'> {
    try {
      const res = await outbox.perform({ kind: 'ack', notificationId: item.latest.id, action })
      markAnswered(item, action)
      return res
    } catch (e) {
      if ((e as ApiError).status === 409) {
        markAnswered(item, action)
        return 'already'
      }
      throw e
    }
  }

  function reset(): void {
    rows.value = []
    loaded.value = false
  }

  return { rows, loaded, loading, error, alerts, open, unreadCount, load, receive, answer, reset }
})
