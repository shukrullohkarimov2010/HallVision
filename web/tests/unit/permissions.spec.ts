import { describe, expect, it } from 'vitest'
import type { Role } from '@/api/types'
import { ABILITIES, can, homeFor, type Ability, type PermissionSubject } from '@/lib/permissions'

const subject = (
  role: Role | null,
  venueId: number | null = null,
  sa = false,
): PermissionSubject => ({
  isSuperAdmin: sa,
  organizationId: 1,
  memberships: role ? [{ organization_id: 1, venue_id: venueId, role }] : [],
})

/** docs/03-api.md section 3, row by row. */
const MATRIX: [Ability, Role[]][] = [
  ['organization.view', ['owner']],
  ['venue.create', ['owner']],
  ['venue.settings', ['owner', 'manager']],
  ['venue.devices', ['owner', 'manager', 'installer']],
  ['hall.view', ['owner', 'manager', 'host', 'waiter', 'installer']],
  ['events.view', ['owner', 'manager', 'host', 'waiter']],
  ['clips.view', ['owner', 'manager']],
  ['analytics.view', ['owner', 'manager']],
  ['analytics.light', ['owner', 'manager', 'host']],
  ['analytics.personal', ['owner', 'manager', 'waiter']],
  ['analytics.waiters', ['owner', 'manager']],
  ['rules.manage', ['owner', 'manager']],
  ['shifts.manage', ['owner', 'manager', 'host']],
  ['team.manage', ['owner', 'manager']],
  ['audit.view', ['owner']],
  ['ai_reports.view', ['owner', 'manager']],
]
const ALL: Role[] = ['owner', 'manager', 'host', 'waiter', 'installer']

describe('permission matrix (03 §3)', () => {
  for (const [ability, allowed] of MATRIX) {
    it(`${ability} → ${allowed.join(', ')}`, () => {
      for (const role of ALL) expect(can(subject(role), ability)).toBe(allowed.includes(role))
    })
  }

  it('super admin may do everything, including admin', () => {
    for (const key of Object.keys(ABILITIES))
      expect(can(subject(null, null, true), key as Ability)).toBe(true)
    expect(can(subject(null, null, true), 'admin')).toBe(true)
    expect(can(subject('owner'), 'admin')).toBe(false)
  })

  it('table.change_status: owner, manager, host and waiter (own tables, server-checked), not installer', () => {
    for (const role of ['owner', 'manager', 'host', 'waiter'] as Role[])
      expect(can(subject(role), 'table.change_status')).toBe(true)
    expect(can(subject('installer'), 'table.change_status')).toBe(false)
  })

  it('a venue-scoped membership only applies to that venue', () => {
    const s = subject('manager', 5)
    expect(can(s, 'venue.settings', 5)).toBe(true)
    expect(can(s, 'venue.settings', 6)).toBe(false)
  })

  it('ignores memberships of other organizations', () => {
    const s: PermissionSubject = {
      isSuperAdmin: false,
      organizationId: 2,
      memberships: [{ organization_id: 1, venue_id: null, role: 'owner' }],
    }
    expect(can(s, 'organization.view')).toBe(false)
  })
})

describe('landing page by role (05 §2)', () => {
  it.each([
    ['owner', '/dashboard'],
    ['manager', '/dashboard'],
    ['waiter', '/waiter'],
    ['host', '/venues/3/hall'],
    ['installer', '/venues/3/setup'],
  ] as [Role, string][])('%s → %s', (role, path) => {
    expect(homeFor(subject(role), 3)).toBe(path)
  })
  it('super admin without an organization lands in /admin', () => {
    expect(homeFor({ isSuperAdmin: true, organizationId: null, memberships: [] }, null)).toBe(
      '/admin',
    )
  })
})
