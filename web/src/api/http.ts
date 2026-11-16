import axios, { type AxiosRequestConfig } from 'axios'
import { emit } from '@/lib/bus'
import { toApiError } from './errors'

export const TOKEN_KEY = 'hv_token'
export const ORG_KEY = 'hv_org'

export const http = axios.create({
  // the native shell has no same-origin backend: VITE_API_URL (e.g. https://app.example.kz) prefixes every call
  baseURL: `${import.meta.env.VITE_API_URL ?? ''}/api/v1`,
  headers: { Accept: 'application/json' },
})

/** Requests that handle errors themselves set `silent: true` (no global toast). */
declare module 'axios' {
  interface AxiosRequestConfig {
    silent?: boolean
    /** The caller renders 402 inline (e.g. the analytics history hint): no global plan modal. */
    noPlanModal?: boolean
  }
}

http.interceptors.request.use((config) => {
  const token = localStorage.getItem(TOKEN_KEY)
  if (token) config.headers.Authorization = `Bearer ${token}`
  const org = localStorage.getItem(ORG_KEY)
  if (org) config.headers['X-Organization-Id'] = org
  config.headers['Accept-Language'] = document.documentElement.lang || 'ru'
  return config
})

http.interceptors.response.use(
  (r) => r,
  (error) => {
    const err = toApiError(error)
    const config = (error?.config ?? {}) as AxiosRequestConfig
    const isAuthCall = String(config.url ?? '').startsWith('/auth/login')
    if (err.status === 401 && !isAuthCall) {
      localStorage.removeItem(TOKEN_KEY)
      emit('unauthenticated', undefined)
    } else if (err.status === 402) {
      if (!config.noPlanModal) emit('plan-limit', err)
    } else if (!config.silent) {
      if (err.status === 403) emit('forbidden', err)
      else if (err.status === 429) emit('rate-limited', err)
      else if (err.status >= 500 || err.status === 0)
        emit('server-error', { error: err, retry: () => http.request(config) })
    }
    return Promise.reject(err)
  },
)

/** Unwraps `{data: …}`. */
export async function get<T>(url: string, config?: AxiosRequestConfig): Promise<T> {
  return (await http.get<{ data: T }>(url, config)).data.data
}
export async function post<T>(
  url: string,
  body?: unknown,
  config?: AxiosRequestConfig,
): Promise<T> {
  return (await http.post<{ data: T }>(url, body, config)).data?.data
}
export async function patch<T>(
  url: string,
  body?: unknown,
  config?: AxiosRequestConfig,
): Promise<T> {
  return (await http.patch<{ data: T }>(url, body, config)).data?.data
}
export async function put<T>(url: string, body?: unknown, config?: AxiosRequestConfig): Promise<T> {
  return (await http.put<{ data: T }>(url, body, config)).data?.data
}
export async function del(url: string, config?: AxiosRequestConfig): Promise<void> {
  await http.delete(url, config)
}

/** Reads every page of a paginated list (per_page = 100, the API maximum). */
export async function getAll<T>(url: string, params: Record<string, unknown> = {}): Promise<T[]> {
  const out: T[] = []
  let page = 1
  for (;;) {
    const res = await http.get<{ data: T[]; meta?: { last_page: number } }>(url, {
      params: { ...params, page, per_page: 100 },
    })
    out.push(...res.data.data)
    const last = res.data.meta?.last_page ?? 1
    if (page >= last || page >= 50) break
    page++
  }
  return out
}
