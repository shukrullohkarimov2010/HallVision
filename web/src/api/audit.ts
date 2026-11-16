import { http } from './http'
import type { AuditLog, Paginated } from './types'

export interface AuditFilters {
  action?: string
  user_id?: number
  from?: string
  to?: string
  page?: number
}

export const auditApi = {
  list: async (f: AuditFilters) =>
    (await http.get<Paginated<AuditLog>>('/audit-logs', { params: { ...f, per_page: 30 } })).data,
}
