/** API resource shapes (docs/03-api.md section 2 and the backend resources). Times are ISO-8601 UTC strings. */

export type Role = 'owner' | 'manager' | 'host' | 'waiter' | 'installer'
export const ROLES: Role[] = ['owner', 'manager', 'host', 'waiter', 'installer']

export type TableStatus =
  'free' | 'seated' | 'waiting' | 'serving' | 'cleaning' | 'reserved' | 'unknown'
export const TABLE_STATUSES: TableStatus[] = [
  'free',
  'seated',
  'waiting',
  'serving',
  'cleaning',
  'reserved',
  'unknown',
]

export type Locale = 'ru' | 'tg' | 'en'

export interface Membership {
  organization_id: number
  venue_id: number | null
  role: Role
}

export interface User {
  id: number
  name: string
  email: string | null
  phone?: string | null
  locale: Locale
  is_super_admin: boolean
  two_factor_enabled?: boolean
  memberships: Membership[]
}

export interface OrganizationRef {
  id: number
  name: string
  plan: string | null
  status: 'trial' | 'active' | 'suspended' | 'cancelled'
}

export interface AuthPayload {
  token?: string
  user?: User
  organizations?: OrganizationRef[]
  requires_two_factor: boolean
  challenge_id?: string
}

export interface PlanLimits {
  max_venues: number | null
  max_cameras: number | null
  max_tables: number | null
  history_days: number | null
  ai_reports: boolean
  api_access: boolean
  clips: boolean
  forecast: boolean
  waiter_kpi: boolean
}
export type PlanFeature = 'ai_reports' | 'api_access' | 'clips' | 'forecast' | 'waiter_kpi'

export interface Organization {
  id: number
  name: string
  slug: string
  status: OrganizationRef['status']
  plan: { id: number; code: string; name: string; limits: PlanLimits } | null
  trial_ends_at: string | null
  settings: Record<string, unknown>
  usage?: { venues: number; cameras: number; tables: number }
}

export type WeekDay = 'mon' | 'tue' | 'wed' | 'thu' | 'fri' | 'sat' | 'sun'
export const WEEK_DAYS: WeekDay[] = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun']
export type WorkingHours = Record<WeekDay, [string, string][]>

export interface Thresholds {
  seat_confirm_sec: number
  leave_confirm_sec: number
  free_confirm_sec: number
  serve_confirm_sec: number
  wait_threshold_sec: number
  cleaning_sla_sec: number
  long_stay_sec: number
  unknown_after_sec: number
  manual_hold_sec: number
}

export type StaffMode = 'uniform' | 'app' | 'both'
export interface HsvRange {
  h: [number, number]
  s: [number, number]
  v: [number, number]
}
export interface VenueSettings {
  thresholds: Thresholds
  staff_detection: { mode: StaffMode; uniform_hsv: HsvRange; min_ratio: number }
  use_tableware: boolean
  notifications: { quiet_hours: { from: string; to: string } | null }
  onboarded_at?: string | null
  setup_progress?: Record<string, boolean>
}

export interface VenuePrivacy {
  clips_enabled: boolean
  blur_faces: boolean
  clip_retention_days: number
}

export interface Venue {
  id: number
  organization_id: number
  name: string
  address: string | null
  city: string | null
  country: string | null
  timezone: string
  locale: Locale
  status: 'active' | 'paused'
  working_hours: WorkingHours
  settings: VenueSettings
  privacy: VenuePrivacy
  created_at: string | null
}

export type ZoneType = 'hall' | 'terrace' | 'bar'
export interface Zone {
  id: number
  venue_id: number
  name: string
  type: ZoneType
  sort: number
}

export interface Layout {
  x: number
  y: number
  w: number
  h: number
  rotation: number
}

export type TableKind = 'table' | 'bar' | 'sofa'
export interface TableTimer {
  type: 'wait' | 'stay' | 'cleaning'
  started_at: string
  threshold_sec: number
  elapsed_sec: number
}
export interface Table {
  id: number
  venue_id: number
  zone_id: number | null
  number: string
  seats: number
  kind: TableKind
  status: TableStatus
  status_since: string | null
  timer: TableTimer | null
  session: {
    id: number
    seated_at: string | null
    guests: number
    first_service_at: string | null
  } | null
  soon_free: boolean
  predicted_free_at: string | null
  layout: Layout
  is_active: boolean
}

export type HallSummary = Record<TableStatus, number>
export interface NextFree {
  table_id: number
  predicted_free_at: string
}
export interface HallState {
  tables: Table[]
  summary: Partial<HallSummary>
  queue: { length: number; est_wait_min: number | null } | null
  next_free: NextFree | null
  devices: { online: number; offline: number }
  server_time: string
}

export type EventType =
  | 'table.seated'
  | 'table.wait_exceeded'
  | 'table.service_started'
  | 'table.guests_left'
  | 'table.cleaning_started'
  | 'table.cleaned'
  | 'table.status_manual'
  | 'table.unknown'
  | 'table.recovered'
  | 'table.long_stay'
  | 'device.online'
  | 'device.offline'
  | 'camera.online'
  | 'camera.offline'
  | 'notification.ack'
export const EVENT_TYPES: EventType[] = [
  'table.seated',
  'table.wait_exceeded',
  'table.service_started',
  'table.guests_left',
  'table.cleaning_started',
  'table.cleaned',
  'table.status_manual',
  'table.unknown',
  'table.recovered',
  'table.long_stay',
  'device.online',
  'device.offline',
  'camera.online',
  'camera.offline',
  'notification.ack',
]
export type EventSource = 'ai' | 'manual' | 'app' | 'system'

export interface HallEvent {
  id: number
  uuid: string
  type: EventType
  table_id: number | null
  table_number: string | null
  session_id: number | null
  from_status: TableStatus | null
  to_status: TableStatus | null
  confidence: number | string | null
  source: EventSource
  user: { id: number; name: string } | null
  occurred_at: string
  clip: { id: number; status: string } | null
  payload: Record<string, unknown>
}

export interface Session {
  id: number
  table_id: number
  table_number: string | null
  seated_at: string
  first_service_at: string | null
  left_at: string | null
  closed_at: string | null
  is_open: boolean
  guests_peak: number
  wait_seconds: number | null
  service_seconds: number | null
  elapsed_seconds: number
  flags: Record<string, boolean>
}

export type DeviceStatus = 'pending' | 'online' | 'offline' | 'disabled'
export interface EdgeDevice {
  id: number
  venue_id: number
  name: string
  status: DeviceStatus
  agent_version: string | null
  model_version: string | null
  config_version: number
  last_heartbeat_at: string | null
  clock_skew_ms: number | null
  clock_skew_alert: boolean
  metrics: Record<string, unknown>
  activated: boolean
  activation_pending: boolean
  activation_expires_at: string | null
  cameras_count?: number
  activation_code?: string
}

export type CameraStatus = 'unknown' | 'online' | 'offline' | 'degraded'
export interface Camera {
  id: number
  venue_id: number
  edge_device_id: number
  name: string
  source_type: 'rtsp' | 'file'
  rtsp_url_masked: string | null
  file_path: string | null
  resolution: { w: number | null; h: number | null }
  fps_target: number
  status: CameraStatus
  last_frame_at: string | null
  snapshot_url: string | null
  snapshot_at: string | null
}

export type Point = [number, number]
export interface Roi {
  id?: number
  table_id: number
  polygon: Point[]
  version?: number
}
export type AreaType = 'entrance_line' | 'queue_area' | 'ignore_area'
export interface CameraArea {
  id?: number
  type: AreaType
  name: string
  geometry: { p1: Point; p2: Point; in_side: 'left' | 'right' } | { polygon: Point[] }
}

export interface Clip {
  id: number
  venue_id: number
  camera_id: number
  event: {
    id: number
    type: EventType
    table_id: number | null
    table_number: string | null
    occurred_at: string
  } | null
  duration_sec: number
  faces_blurred: boolean
  status: 'pending' | 'ready' | 'failed'
  expires_at: string | null
  created_at: string | null
}

export interface TeamMember {
  id: number
  user: { id: number; name: string; email: string | null; phone: string | null }
  venue_id: number | null
  role: Role
  created_at: string | null
  last_login_at?: string | null
}

export interface Invitation {
  id: number
  venue_id: number | null
  email: string | null
  phone: string | null
  role: Role
  status: 'pending' | 'expired' | 'accepted'
  expires_at: string | null
  accept_url?: string
  organization?: { id: number; name: string }
  venue?: { id: number; name: string } | null
}

export interface Shift {
  id: number
  venue_id: number
  user_id: number
  user?: { id: number; name: string }
  started_at: string
  ended_at: string | null
  assignments?: Assignment[]
}
export interface Assignment {
  id?: number
  user_id: number
  zone_id?: number | null
  table_id?: number | null
}

export type RuleType =
  'wait_exceeded' | 'cleaning_exceeded' | 'long_stay' | 'device_offline' | 'camera_offline'
export interface NotificationRule {
  id: number
  venue_id: number
  zone_id: number | null
  type: RuleType
  threshold_seconds: number | null
  repeat_seconds: number | null
  max_repeats: number
  recipient_roles: Role[]
  escalate_after_seconds: number | null
  escalate_roles: Role[]
  quiet_hours: { from: string; to: string } | null
  is_active: boolean
}

export type AckAction = 'accepted' | 'on_my_way' | 'false_alarm'
export interface AppNotification {
  id: string
  type: string
  title: string
  body: string
  table_id: number | null
  data: {
    table_id?: number
    table_number?: string
    venue_id?: number
    type?: string
    deep_link?: string
    resolved_at?: string
    alert_id?: string
    kind?: 'alert' | 'escalation' | 'summary'
  } & Record<string, unknown>
  status: string
  sent_at: string | null
  acknowledged_at: string | null
  ack_action: AckAction | null
  repeat_no: number
}

export interface Paginated<T> {
  data: T[]
  meta: { page: number; per_page: number; total: number; last_page: number }
}

export interface AuditLog {
  id: number
  user: { id: number; name: string } | null
  user_id?: number | null
  action: string
  subject_type: string
  subject_id: number | null
  before: Record<string, unknown> | null
  after: Record<string, unknown> | null
  ip: string | null
  created_at: string
}
