import { computed } from 'vue'
import type { Ability } from '@/lib/permissions'
import { useAuthStore } from '@/stores/auth'

/** `can('table.change_status', venueId)` against the 03 §3 matrix for the current organization. */
export function usePermissions() {
  const auth = useAuthStore()
  return {
    can: (ability: Ability, venueId?: number | null) => auth.can(ability, venueId),
    roles: computed(() => auth.roles),
    isSuperAdmin: computed(() => auth.user?.is_super_admin ?? false),
  }
}
