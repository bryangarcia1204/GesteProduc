import { createRouter, createWebHistory } from 'vue-router'
import { useAuth } from '../stores/auth'
import { useBusiness } from '../stores/business'
import { NAV } from '../modules'
import { portal, isBusinessPortal } from '../portal'

const tenantViews = {
  dashboard: () => import('../views/DashboardView.vue'),
  pos: () => import('../views/PosView.vue'),
  orders: () => import('../views/OrdersView.vue'),
  kitchen: () => import('../views/KitchenView.vue'),
  reservations: () => import('../views/ReservationsView.vue'),
  customers: () => import('../views/CustomersView.vue'),
  cash: () => import('../views/CashView.vue'),
  debts: () => import('../views/DebtsView.vue'),
  products: () => import('../views/ProductsView.vue'),
  inventory: () => import('../views/InventoryView.vue'),
  suppliers: () => import('../views/SuppliersView.vue'),
  site: () => import('../views/SiteView.vue'),
  reports: () => import('../views/ReportsView.vue'),
  settings: () => import('../views/SettingsView.vue'),
}

const router = createRouter({
  history: createWebHistory(),
  routes: [
    // main platform: GesteProduc accounts
    { path: '/login', name: 'login', component: () => import('../views/AuthView.vue'), meta: { guest: true } },
    { path: '/registro', name: 'register', component: () => import('../views/AuthView.vue'), meta: { guest: true } },
    // business address: staff sign-in
    { path: '/acceso', name: 'portal-login', component: () => import('../views/AuthView.vue'), meta: { guest: true } },
    // "/" = list of businesses (main) or the public page (business address)
    { path: '/', name: 'home', component: () => import('../views/HomeView.vue') },
    // address of each business on the platform's own address (no domain needed):
    //   /n/{slug}         public page (menu / catalog)
    //   /n/{slug}/acceso  staff sign-in
    { path: '/n/:pslug', name: 'public-page', component: () => import('../views/PublicPageView.vue'), meta: { public: true } },
    { path: '/n/:pslug/acceso', name: 'business-login', component: () => import('../views/AuthView.vue'), meta: { guest: true, bizLogin: true } },
    { path: '/p/:pslug', redirect: (to) => ({ name: 'public-page', params: to.params }) },
    { path: '/nuevo', name: 'new-business', component: () => import('../views/NewBusinessView.vue') },
    {
      path: '/b/:slug',
      component: () => import('../views/BusinessLayout.vue'),
      children: [
        { path: '', redirect: (to) => ({ name: 'dashboard', params: to.params }) },
        ...NAV.map((n) => ({ path: n.name, name: n.name, component: tenantViews[n.name], meta: { nav: n } })),
      ],
    },
    { path: '/:pathMatch(.*)*', redirect: '/' },
  ],
})

router.beforeEach(async (to) => {
  const auth = useAuth()
  const own = portal.business?.slug

  if (isBusinessPortal()) {
    // At a business address only that business exists
    if (['login', 'register', 'new-business'].includes(to.name)) return { name: 'portal-login' }
    if (to.name === 'home' || to.meta.public) return true
    if (to.params.slug && to.params.slug !== own) return { name: 'dashboard', params: { slug: own } }
    if (to.meta.guest) return auth.isLogged ? { name: 'dashboard', params: { slug: own } } : true
    if (!auth.isLogged) return { name: 'portal-login', query: { r: to.fullPath } }
  } else {
    if (to.name === 'portal-login') return { name: 'login' }
    if (to.meta.public) return true
    if (to.meta.guest) {
      if (!auth.isLogged) return true
      // already signed in: go to that business (or to the platform)
      return to.meta.bizLogin ? { name: 'dashboard', params: { slug: to.params.pslug } } : '/'
    }
    if (!auth.isLogged) return { name: 'login', query: { r: to.fullPath } }
  }

  await auth.fetchMe().catch(() => {})

  // Staff accounts only exist inside their business: no "Mis negocios", no other business
  if (auth.isStaff) {
    const mine = auth.user.business_slug
    if (!mine) {
      await auth.logout()
      return { name: 'login', query: { staff: 1 } }
    }
    if (to.params.slug !== mine) return { name: 'dashboard', params: { slug: mine } }
  }

  if (to.params.slug) {
    const biz = useBusiness()
    try {
      await biz.load(to.params.slug)
    } catch {
      return isBusinessPortal() ? { name: 'home' } : '/'
    }
    const nav = to.meta.nav
    if (nav) {
      if (nav.module && !biz.has(nav.module)) return { name: 'dashboard', params: to.params }
      if (nav.roles && !biz.can(...nav.roles)) return { name: biz.role === 'cocina' && biz.has('kitchen') ? 'kitchen' : 'dashboard', params: to.params }
    }
  }
  return true
})

export default router
