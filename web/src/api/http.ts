import axios from 'axios'

export const TOKEN_KEY = 'hv_token'
export const ORG_KEY = 'hv_org'

export const http = axios.create({
  baseURL: '/api/v1',
  headers: { Accept: 'application/json' },
})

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
    if (error.response?.status === 401) {
      localStorage.removeItem(TOKEN_KEY)
      window.dispatchEvent(new CustomEvent('hv:unauthenticated'))
    }
    if (error.response?.status === 402) {
      window.dispatchEvent(new CustomEvent('hv:plan-limit', { detail: error.response.data?.error }))
    }
    return Promise.reject(error)
  },
)
