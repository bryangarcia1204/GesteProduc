import axios from 'axios'
import { toast } from './composables/toast'
import { loginPath } from './portal'

const api = axios.create({
  baseURL: import.meta.env.VITE_API_URL || '/api',
  headers: { Accept: 'application/json' },
})

api.interceptors.request.use((config) => {
  const token = localStorage.getItem('gp_token')
  if (token) config.headers.Authorization = `Bearer ${token}`
  return config
})

api.interceptors.response.use(
  (r) => r,
  (error) => {
    if (error.response?.status === 401 && !error.config.url.endsWith('/login')) {
      localStorage.removeItem('gp_token')
      if (location.pathname !== loginPath()) location.href = loginPath()
    }
    return Promise.reject(error)
  },
)

/** Human readable message from a Laravel error response. */
export function errorMessage(e) {
  const d = e?.response?.data
  if (d?.errors) return Object.values(d.errors).flat()[0]
  return d?.message || e?.message || 'Error inesperado'
}

/** Calls fn and shows a toast if it fails. Returns undefined on error. */
export async function attempt(fn, okMessage) {
  try {
    const r = await fn()
    if (okMessage) toast(okMessage, 'ok')
    return r ?? true
  } catch (e) {
    toast(errorMessage(e), 'error')
  }
}

export default api
