<template>
  <div v-if="biz.current" class="layout" :style="{ '--accent': biz.color }">
    <aside :class="{ open: menuOpen }">
      <RouterLink v-if="!isBusinessPortal() && !auth.isStaff" to="/" class="back small">← Mis negocios</RouterLink>
      <RouterLink v-else :to="publicPath(biz.slug)" class="back small">🌐 Ver página pública</RouterLink>
      <div class="biz">
        <span class="icon">{{ biz.current.type_info.icon }}</span>
        <div>
          <strong>{{ biz.current.name }}</strong>
          <div class="small sub">{{ biz.current.type_info.label }} · {{ ROLES[biz.role] }}</div>
        </div>
      </div>
      <nav>
        <RouterLink v-for="n in nav" :key="n.name" :to="{ name: n.name, params: { slug: biz.slug } }" class="nav" @click="menuOpen = false">
          <span>{{ n.icon }}</span>{{ typeof n.label === 'function' ? n.label(biz) : n.label }}
        </RouterLink>
      </nav>
      <div class="foot small">
        <div>{{ auth.user?.name }}</div>
        <button class="btn sm" @click="logout">Cerrar sesión</button>
      </div>
    </aside>
    <div class="main">
      <header class="mobile row">
        <button class="btn sm" @click="menuOpen = !menuOpen">☰</button>
        <strong>{{ biz.current.type_info.icon }} {{ biz.current.name }}</strong>
      </header>
      <RouterView :key="route.fullPath" />
    </div>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuth } from '../stores/auth'
import { useBusiness } from '../stores/business'
import { NAV, ROLES } from '../modules'
import { isBusinessPortal, loginPath, publicPath } from '../portal'

const biz = useBusiness()
const auth = useAuth()
const route = useRoute()
const router = useRouter()
const menuOpen = ref(false)
const nav = computed(() => NAV.filter((n) => (!n.module || biz.has(n.module)) && biz.can(...n.roles)))

async function logout() {
  await auth.logout()
  biz.current = null
  router.push(loginPath())
}
</script>

<style scoped>
.layout { display: flex; min-height: 100vh; }
aside { width: 250px; flex-shrink: 0; background: #0f172a; color: #e2e8f0; display: flex; flex-direction: column; padding: 1rem .8rem; position: sticky; top: 0; height: 100vh; overflow-y: auto; }
.back { color: #94a3b8; text-decoration: none; margin-bottom: 1rem; }
.biz { display: flex; gap: .7rem; align-items: center; padding: .8rem; border-radius: 10px; background: color-mix(in srgb, var(--accent) 35%, #0f172a); margin-bottom: 1rem; }
.biz .icon { font-size: 1.8rem; }
.sub { color: #cbd5e1; }
nav { display: flex; flex-direction: column; gap: 2px; flex: 1; }
.nav { display: flex; gap: .7rem; padding: .6rem .7rem; border-radius: 8px; text-decoration: none; color: #cbd5e1; font-size: .93rem; }
.nav:hover { background: #1e293b; }
.nav.router-link-active { background: var(--accent); color: #fff; }
.foot { border-top: 1px solid #1e293b; padding-top: .8rem; display: flex; justify-content: space-between; align-items: center; gap: .5rem; }
.foot .btn { background: transparent; color: #cbd5e1; border-color: #334155; }
.main { flex: 1; min-width: 0; }
.mobile { display: none; padding: .6rem 1rem; background: #fff; border-bottom: 1px solid var(--border); }
@media (max-width: 900px) {
  aside { position: fixed; z-index: 800; left: -260px; transition: left .2s; }
  aside.open { left: 0; }
  .mobile { display: flex; }
}
</style>
