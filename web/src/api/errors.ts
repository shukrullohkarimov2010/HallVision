import { isAxiosError } from 'axios'

/** Error codes from docs/03-api.md section 1. */
export type ApiErrorCode =
  | 'unauthenticated'
  | 'forbidden'
  | 'not_found'
  | 'validation_failed'
  | 'conflict'
  | 'rate_limited'
  | 'plan_limit_reached'
  | 'two_factor_required'
  | 'invalid_credentials'
  | 'device_not_activated'
  | 'invalid_activation_code'
  | 'table_locked'
  | 'server_error'
  | 'not_implemented'
  | 'network'

export interface ApiError {
  status: number
  code: ApiErrorCode
  message: string
  details: Record<string, unknown>
}

const BY_STATUS: Record<number, ApiErrorCode> = {
  401: 'unauthenticated',
  402: 'plan_limit_reached',
  403: 'forbidden',
  404: 'not_found',
  409: 'conflict',
  422: 'validation_failed',
  429: 'rate_limited',
  501: 'not_implemented',
}

function isApiError(e: unknown): e is ApiError {
  if (typeof e !== 'object' || e === null || isAxiosError(e)) return false
  const o = e as Partial<ApiError>
  return (
    typeof o.status === 'number' &&
    typeof o.code === 'string' &&
    typeof o.message === 'string' &&
    typeof o.details === 'object'
  )
}

/** Normalizes anything thrown by axios (or elsewhere) to the API error envelope. */
export function toApiError(e: unknown): ApiError {
  // the response interceptor in http.ts already rejects with a normalized ApiError: pass it through
  if (isApiError(e)) return e
  if (isAxiosError(e)) {
    if (!e.response) return { status: 0, code: 'network', message: e.message, details: {} }
    const status = e.response.status
    const body = e.response.data as { error?: Partial<ApiError> } | undefined
    const err = body?.error
    return {
      status,
      code: (err?.code as ApiErrorCode) ?? BY_STATUS[status] ?? 'server_error',
      message: err?.message ?? '',
      details: (err?.details as Record<string, unknown>) ?? {},
    }
  }
  return { status: 0, code: 'server_error', message: String(e), details: {} }
}

/** 422 details → `{ field: firstMessage }` (nested names like `items.0.polygon` are kept as-is). */
export function fieldErrors(e: ApiError): Record<string, string> {
  if (e.code !== 'validation_failed') return {}
  const out: Record<string, string> = {}
  for (const [field, msgs] of Object.entries(e.details)) {
    if (Array.isArray(msgs) && msgs.length) out[field] = String(msgs[0])
    else if (typeof msgs === 'string') out[field] = msgs
  }
  return out
}
