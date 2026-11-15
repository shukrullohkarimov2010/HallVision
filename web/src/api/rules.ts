import { del, getAll, patch, post } from './http'
import type { NotificationRule } from './types'

export type RuleInput = Partial<Omit<NotificationRule, 'id' | 'venue_id'>>

export const rulesApi = {
  list: (venueId: number) => getAll<NotificationRule>(`/venues/${venueId}/notification-rules`),
  create: (venueId: number, body: RuleInput) =>
    post<NotificationRule>(`/venues/${venueId}/notification-rules`, body, { silent: true }),
  update: (id: number, body: RuleInput) =>
    patch<NotificationRule>(`/notification-rules/${id}`, body, { silent: true }),
  remove: (id: number) => del(`/notification-rules/${id}`, { silent: true }),
}
