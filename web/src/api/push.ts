import { http } from './http'

export interface PushTokenInput {
  platform: 'ios' | 'android' | 'web'
  token: string
  subscription?: { endpoint: string; keys: { p256dh: string; auth: string } }
  device_name?: string
}

/** `POST/DELETE /devices/push-token` (03 §5): upsert by token; the same token always belongs to the last user. */
export const pushApi = {
  register: async (body: PushTokenInput): Promise<void> => {
    await http.post('/devices/push-token', body, { silent: true })
  },
  unregister: async (token: string): Promise<void> => {
    await http.delete('/devices/push-token', { data: { token }, silent: true })
  },
}
