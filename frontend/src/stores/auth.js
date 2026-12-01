import { defineStore } from 'pinia'
import api from '../api'
import { setStaffSlug } from '../portal'

export const useAuth = defineStore('auth', {
  state: () => ({ user: null, token: localStorage.getItem('gp_token') }),
  getters: {
    isLogged: (s) => !!s.token,
    isStaff: (s) => !!s.user?.business_id,
  },
  actions: {
    setSession({ user, token }) {
      this.user = user
      this.token = token
      localStorage.setItem('gp_token', token)
    },
    async login(email, password) {
      const { data } = await api.post('/login', { email, password })
      this.setSession(data)
      setStaffSlug(null)
    },
    /** Sign-in at a business' own address (staff username or owner email). */
    async portalLogin(slug, login, password) {
      const { data } = await api.post(`/portal/${slug}/login`, { login, password })
      this.setSession(data)
      setStaffSlug(data.user.business_id ? slug : null)
    },
    async register(payload) {
      const { data } = await api.post('/register', payload)
      this.setSession(data)
    },
    async fetchMe(force = false) {
      if (!this.token || (this.user && !force)) return
      const { data } = await api.get('/me')
      this.user = data
    },
    async logout() {
      try { await api.post('/logout') } catch { /* ignore */ }
      this.user = null
      this.token = null
      localStorage.removeItem('gp_token')
    },
  },
})
