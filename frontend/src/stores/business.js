import { defineStore } from 'pinia'
import api from '../api'

/** The business currently opened; every tenant call goes to /b/{slug}/... */
export const useBusiness = defineStore('business', {
  state: () => ({ current: null, cashOpen: null }),
  getters: {
    slug: (s) => s.current?.slug,
    role: (s) => s.current?.role,
    color: (s) => s.current?.type_info?.color || '#334155',
    kitchenLabel: (s) => s.current?.type_info?.kitchen_label || 'Cocina',
  },
  actions: {
    async load(slug) {
      if (this.current?.slug === slug) return this.current
      const { data } = await api.get(`/businesses/${slug}`)
      this.current = data
      this.cashOpen = null
      return data
    },
    has(module) {
      return !!this.current?.modules?.includes(module)
    },
    can(...roles) {
      return roles.includes(this.current?.role)
    },
    url(path) {
      return `/b/${this.current.slug}/${path.replace(/^\//, '')}`
    },
    get(path, params) { return api.get(this.url(path), { params }).then((r) => r.data) },
    post(path, body) { return api.post(this.url(path), body).then((r) => r.data) },
    put(path, body) { return api.put(this.url(path), body).then((r) => r.data) },
    del(path) { return api.delete(this.url(path)).then((r) => r.data) },
    money(v) {
      const n = Number(v || 0)
      try {
        return new Intl.NumberFormat('es', { style: 'currency', currency: this.current?.currency || 'USD' }).format(n)
      } catch {
        return `${this.current?.currency || ''} ${n.toFixed(2)}`
      }
    },
    /**
     * Unit costs (per g, per ml…): like money(), but keeps up to 6 decimals when the value has
     * fractions of a cent (0,0021 or 0,00199 per g would show as 0,00 with money()). Costs are
     * stored with 6 decimals, so a kg → g conversion (÷ 1000) does not lose digits.
     */
    unitCost(v) {
      const n = Number(v || 0)
      const fractionOfCent = Math.abs(n * 100 - Math.round(n * 100)) > 1e-7
      const currency = this.current?.currency || 'USD'
      try {
        const base = new Intl.NumberFormat('es', { style: 'currency', currency })
        const min = base.resolvedOptions().minimumFractionDigits
        return fractionOfCent
          ? new Intl.NumberFormat('es', { style: 'currency', currency, minimumFractionDigits: min, maximumFractionDigits: Math.max(min, 6) }).format(n)
          : base.format(n)
      } catch {
        return `${this.current?.currency || ''} ${fractionOfCent ? String(+n.toFixed(6)) : n.toFixed(2)}`
      }
    },
  },
})
