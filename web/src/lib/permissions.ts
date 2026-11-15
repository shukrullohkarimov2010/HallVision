import type { Membership, Role } from '@/api/types'

/**
 * Client copy of the permission matrix (docs/03-api.md section 3), same ability names as
 * backend `App\Support\PermissionMatrix`. The server is authoritative; the UI only hides what would be refused.
 */
export const ABILITIES = {
  'organization.view': ['owner'],
  'organization.update': ['owner'],
  'organization.plan': ['owner'],
  'venue.create': ['owner'],
  'venue.delete': ['owner'],
  'venue.settings': ['owner', 'manager'],
  'venue.tables': ['owner', 'manager', 'installer'],
  'venue.devices': ['owner', 'manager', 'installer'],
  'hall.view': ['owner', 'manager', 'host', 'waiter', 'installer'],
  'table.status': ['owner', 'manager', 'host'],
  'events.view': ['owner', 'manager', 'host', 'waiter'],
  'clips.view': ['owner', 'manager'],
  'analytics.view': ['owner', 'manager'],
  'analytics.light': ['owner', 'manager', 'host'],
  'analytics.personal': ['owner', 'manager', 'waiter'],
  'analytics.waiters': ['owner', 'manager'],
  'rules.manage': ['owner', 'manager'],
  'shifts.manage': ['owner', 'manager', 'host'],
  'shifts.own': ['owner', 'manager', 'host', 'waiter'],
  'team.manage': ['owner', 'manager'],
  'audit.view': ['owner'],
  'ai_reports.view': ['owner', 'manager'],
  'setup.access': ['owner', 'manager', 'installer'],
  'waiter.app': ['owner', 'manager', 'host', 'waiter'],
  'dashboard.view': ['owner', 'manager'],
  'hallscreen.view': ['owner', 'manager', 'host'],
} as const satisfies Record<string, readonly Role[]>

export type Ability = keyof typeof ABILITIES | 'table.change_status' | 'admin'

const ALIASES: Partial<Record<Ability, keyof typeof ABILITIES>> = {
  'table.change_status': 'table.status',
}

export interface PermissionSubject {
  isSuperAdmin: boolean
  memberships: Membership[]
  organizationId: number | null
}

/** Roles the user holds in the organization, optionally narrowed to a venue (org-wide memberships always count). */
export function rolesFor(s: PermissionSubject, venueId?: number | null): Role[] {
  return s.memberships
    .filter((m) => m.organization_id === s.organizationId)
    .filter((m) => venueId == null || m.venue_id === null || m.venue_id === venueId)
    .map((m) => m.role)
}

export function can(s: PermissionSubject, ability: Ability, venueId?: number | null): boolean {
  if (s.isSuperAdmin) return true
  if (ability === 'admin') return false
  const key = ALIASES[ability] ?? (ability as keyof typeof ABILITIES)
  const allowed = ABILITIES[key] as readonly Role[]
  // Waiter special case (03 §3 footnote): may change status of own tables; the server checks assignment.
  if (key === 'table.status' && rolesFor(s, venueId).includes('waiter')) return true
  return rolesFor(s, venueId).some((r) => allowed.includes(r))
}

/** Landing page by role (05 §2): waiter → /waiter, host → /hall, otherwise the dashboard. */
export function homeFor(s: PermissionSubject, firstVenueId: number | null): string {
  if (s.isSuperAdmin && s.organizationId === null) return '/admin'
  const roles = rolesFor(s)
  if (roles.includes('owner') || roles.includes('manager') || s.isSuperAdmin) return '/dashboard'
  if (roles.includes('host')) return firstVenueId ? `/venues/${firstVenueId}/hall` : '/profile'
  if (roles.includes('waiter')) return '/waiter'
  if (roles.includes('installer'))
    return firstVenueId ? `/venues/${firstVenueId}/setup` : '/profile'
  return '/profile'
}
