import { reactive } from 'vue'

/**
 * Where is the app being opened from?
 *  - main platform (localhost:5173 / gesteproduc.com): owners create and manage
 *    their businesses.
 *  - a business address ({slug}.localhost:5173, its own port, or its own
 *    domain): the public page of that business, and the sign-in of its staff.
 */
export const portal = reactive({ mode: 'main', business: null, ready: false })

const API = import.meta.env.VITE_API_URL || '/api'

export async function resolvePortal() {
  try {
    const r = await fetch(`${API}/portal/resolve?host=${encodeURIComponent(location.host)}`, { headers: { Accept: 'application/json' } })
    if (r.ok) Object.assign(portal, await r.json())
  } catch {
    /* API unreachable: behave as the main platform */
  }
  portal.ready = true
  return portal
}

export const isBusinessPortal = () => portal.mode === 'business'

/*
 * Without an own domain (e.g. Railway) every business lives at /n/{slug} on
 * the same address as the platform. The business of a staff account is kept
 * so that, after signing out or when the session expires, they go back to
 * their business' sign-in and not to the platform's.
 */
const STAFF_KEY = 'gp_staff_slug'
export const staffSlug = () => localStorage.getItem(STAFF_KEY)
export const setStaffSlug = (slug) => (slug ? localStorage.setItem(STAFF_KEY, slug) : localStorage.removeItem(STAFF_KEY))

/** Public page and staff sign-in of a business, for the current address. */
export const publicPath = (slug) => (isBusinessPortal() ? '/' : `/n/${slug}`)
export const businessLoginPath = (slug) => (isBusinessPortal() ? '/acceso' : `/n/${slug}/acceso`)

/** Sign-in page for the current address / account. */
export function loginPath() {
  if (isBusinessPortal()) return '/acceso'
  const slug = staffSlug()
  return slug ? `/n/${slug}/acceso` : '/login'
}
