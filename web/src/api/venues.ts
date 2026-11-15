import { del, get, getAll, http, patch, post, put } from './http'
import type {
  Camera,
  CameraArea,
  EdgeDevice,
  HallEvent,
  HallState,
  Layout,
  Organization,
  Paginated,
  Roi,
  Session,
  Table,
  TableStatus,
  Venue,
  VenuePrivacy,
  VenueSettings,
  Zone,
} from './types'

type VenueInput = Partial<
  Pick<
    Venue,
    'name' | 'address' | 'city' | 'country' | 'timezone' | 'locale' | 'working_hours' | 'status'
  >
>

export const orgApi = {
  show: () => get<Organization>('/organization'),
  update: (body: { name?: string; settings?: Record<string, unknown> }) =>
    patch<Organization>('/organization', body, { silent: true }),
}

export const venuesApi = {
  list: () => getAll<Venue>('/venues'),
  show: (id: number) => get<Venue>(`/venues/${id}`),
  create: (body: VenueInput) => post<Venue>('/venues', body, { silent: true }),
  update: (id: number, body: VenueInput) => patch<Venue>(`/venues/${id}`, body, { silent: true }),
  remove: (id: number) => del(`/venues/${id}`),
  settings: (id: number) => get<VenueSettings>(`/venues/${id}/settings`),
  updateSettings: (id: number, body: Partial<VenueSettings> | Record<string, unknown>) =>
    patch<VenueSettings>(`/venues/${id}/settings`, body, { silent: true }),
  privacy: (id: number) => get<VenuePrivacy>(`/venues/${id}/privacy`),
  updatePrivacy: (id: number, body: Partial<VenuePrivacy> & { confirm_responsibility?: boolean }) =>
    patch<VenuePrivacy>(`/venues/${id}/privacy`, body, { silent: true }),
}

export const zonesApi = {
  list: (venueId: number) => getAll<Zone>(`/venues/${venueId}/zones`),
  create: (venueId: number, body: Partial<Zone>) =>
    post<Zone>(`/venues/${venueId}/zones`, body, { silent: true }),
  update: (id: number, body: Partial<Zone>) => patch<Zone>(`/zones/${id}`, body, { silent: true }),
  remove: (id: number) => del(`/zones/${id}`),
}

export const tablesApi = {
  list: (venueId: number) => getAll<Table>(`/venues/${venueId}/tables`),
  create: (venueId: number, body: Partial<Table>) =>
    post<Table>(`/venues/${venueId}/tables`, body, { silent: true }),
  update: (id: number, body: Partial<Table>) =>
    patch<Table>(`/tables/${id}`, body, { silent: true }),
  remove: (id: number) => del(`/tables/${id}`),
  bulkLayout: (venueId: number, items: { id: number; layout: Layout }[]) =>
    post<Table[]>(`/venues/${venueId}/tables/bulk-layout`, { items }, { silent: true }),
  setStatus: (id: number, status: TableStatus, reason?: string) =>
    patch<Table>(`/tables/${id}/status`, { status, reason: reason || undefined }, { silent: true }),
  serviceStarted: (id: number) =>
    post<Table>(`/tables/${id}/service-started`, undefined, { silent: true }),
  cleaned: (id: number) => post<Table>(`/tables/${id}/cleaned`, undefined, { silent: true }),
  feedback: (
    id: number,
    body: { kind: 'wrong_status'; expected_status: TableStatus; note?: string },
  ) => post<void>(`/tables/${id}/feedback`, body, { silent: true }),
  sessions: (id: number) => get<Session[]>(`/tables/${id}/sessions`),
}

export const hallApi = {
  state: (venueId: number) => get<HallState>(`/venues/${venueId}/hall-state`, { silent: true }),
  events: async (venueId: number, params: Record<string, unknown>) =>
    (await http.get<Paginated<HallEvent>>(`/venues/${venueId}/events`, { params })).data,
}

export const devicesApi = {
  list: (venueId: number) => getAll<EdgeDevice>(`/venues/${venueId}/edge-devices`),
  show: (id: number) => get<EdgeDevice>(`/edge-devices/${id}`, { silent: true }),
  create: (venueId: number, name: string) =>
    post<EdgeDevice>(`/venues/${venueId}/edge-devices`, { name }, { silent: true }),
  update: (id: number, body: { name?: string; status?: 'disabled' | 'enabled' }) =>
    patch<EdgeDevice>(`/edge-devices/${id}`, body, { silent: true }),
  remove: (id: number) => del(`/edge-devices/${id}`, { silent: true }),
}

export interface CameraInput {
  name: string
  edge_device_id: number
  source_type: 'rtsp' | 'file'
  rtsp_url?: string | null
  file_path?: string | null
  fps_target: number
}

export const camerasApi = {
  list: (venueId: number) => getAll<Camera>(`/venues/${venueId}/cameras`),
  show: (id: number) => get<Camera>(`/cameras/${id}`, { silent: true }),
  create: (venueId: number, body: CameraInput) =>
    post<Camera>(`/venues/${venueId}/cameras`, body, { silent: true }),
  update: (id: number, body: Partial<CameraInput>) =>
    patch<Camera>(`/cameras/${id}`, body, { silent: true }),
  remove: (id: number) => del(`/cameras/${id}`, { silent: true }),
  test: (id: number) =>
    post<{ command_id: number }>(`/cameras/${id}/test`, undefined, { silent: true }),
  requestSnapshot: (id: number) =>
    post<{ command_id: number }>(`/cameras/${id}/snapshot`, undefined, { silent: true }),
  snapshot: (id: number) =>
    get<{ url: string; taken_at: string | null }>(`/cameras/${id}/snapshot`, { silent: true }),
  rois: (id: number) => get<Roi[]>(`/cameras/${id}/rois`),
  saveRois: (id: number, items: Roi[]) =>
    put<Roi[]>(
      `/cameras/${id}/rois`,
      { items: items.map((r) => ({ table_id: r.table_id, polygon: r.polygon })) },
      { silent: true },
    ),
  areas: (id: number) => get<CameraArea[]>(`/cameras/${id}/areas`),
  saveAreas: (id: number, items: CameraArea[]) =>
    put<CameraArea[]>(`/cameras/${id}/areas`, { items }, { silent: true }),
}
