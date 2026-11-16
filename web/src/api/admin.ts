import { http, patch, post, get } from './http'
import type { DeviceStatus, EdgeDevice, OrganizationRef, Paginated } from './types'

export interface AdminOrganization {
  id: number
  name: string
  slug: string
  status: OrganizationRef['status']
  plan: { id: number; code: string } | null
  trial_ends_at: string | null
  suspended_at: string | null
  venues_count: number | null
  members_count: number | null
  created_at: string | null
  /** Optional: the backend may add the owner to make "sign in as" a one-click action (see decisions). */
  owner?: { id: number; name: string; email: string | null } | null
}

export interface AdminDevice extends EdgeDevice {
  organization_id: number
}

export interface AdminDeviceMetrics {
  id: number
  organization_id: number
  venue_id: number
  status: DeviceStatus
  last_heartbeat_at: string | null
  agent_version: string | null
  model_version: string | null
  config_version: number
  clock_skew_ms: number | null
  ip: string | null
  metrics: Record<string, number | string | null>
  cameras: { id: number; name: string; status: string; last_frame_at: string | null }[]
}

export type DeviceCommandType =
  | 'restart_camera'
  | 'refresh_config'
  | 'snapshot'
  | 'test_camera'
  | 'capture_clip'
  | 'upload_logs'
  | 'reboot'

export interface AdminStats {
  organizations: Record<string, number>
  venues: number
  devices: Record<string, number>
  cameras: number
  events_last_24h: number
  queues: Record<string, number | null>
  server_time: string
}

export interface Impersonation {
  token: string
  expires_at: string
  user: { id: number; name: string; email: string | null }
  impersonated_by: { id: number; name: string }
}

export const adminApi = {
  organizations: async (params: { status?: string; q?: string; page?: number }) =>
    (
      await http.get<Paginated<AdminOrganization>>('/admin/organizations', {
        params: { ...params, per_page: 50 },
      })
    ).data,
  updateOrganization: (
    id: number,
    body: { status?: string; plan_id?: number | null; trial_ends_at?: string | null },
  ) => patch<AdminOrganization>(`/admin/organizations/${id}`, body, { silent: true }),
  devices: async (params: { status?: string; page?: number }) =>
    (
      await http.get<Paginated<AdminDevice>>('/admin/edge-devices', {
        params: { ...params, per_page: 50 },
      })
    ).data,
  deviceMetrics: (id: number) => get<AdminDeviceMetrics>(`/admin/edge-devices/${id}/metrics`),
  command: (id: number, type: DeviceCommandType, payload?: Record<string, unknown>) =>
    post<{ command_id: number; type: string; status: string }>(
      `/admin/edge-devices/${id}/commands`,
      { type, payload },
      { silent: true },
    ),
  stats: () => get<AdminStats>('/admin/stats'),
  impersonate: (userId: number) =>
    post<Impersonation>(`/admin/impersonate/${userId}`, undefined, { silent: true }),
}
