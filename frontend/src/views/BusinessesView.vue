<template>
  <div class="wrap">
    <header class="row top">
      <strong class="brand">🏪 GesteProduc</strong>
      <span class="spacer" />
      <span class="muted small">{{ auth.user?.name }}</span>
      <button class="btn sm" @click="logout">Salir</button>
    </header>
    <main class="page">
      <div class="page-head">
        <div>
          <h1>Mis negocios</h1>
          <p class="small muted sub">Administra cada negocio, diseña su página pública y comparte con tus trabajadores su dirección de acceso.</p>
        </div>
        <span class="spacer" />
        <RouterLink class="btn primary" to="/nuevo">＋ Nuevo negocio</RouterLink>
      </div>

      <div v-if="loading" class="empty">Cargando…</div>
      <div v-else-if="!list.length" class="card empty">
        <p>Aún no tienes negocios. Crea el primero y elige el tipo de servicio: se instalarán en tu base de datos sus tablas, su sistema a la medida y su página pública.</p>
        <RouterLink class="btn primary" to="/nuevo">Crear mi negocio</RouterLink>
      </div>

      <template v-else>
        <!-- Avisos de todos los negocios -->
        <section v-if="allNotices.length" class="card notices">
          <h2>🔔 Avisos</h2>
          <ul>
            <li v-for="(n, i) in allNotices" :key="i" :class="n.level">
              <strong>{{ n.biz.name }}:</strong> {{ n.text }}
              <RouterLink v-if="n.to" class="small" :to="`/b/${n.biz.slug}/${n.to}`">Ver →</RouterLink>
            </li>
          </ul>
        </section>

        <div class="grid list">
          <article v-for="b in list" :key="b.id" class="card biz" :style="{ '--c': b.type_info.color }">
            <div class="row head">
              <span class="icon">{{ b.type_info.icon }}</span>
              <div class="title">
                <h2>{{ b.name }}</h2>
                <div class="row small">
                  <span class="badge">{{ b.type_info.label }}</span>
                  <span class="badge info">{{ ROLES[b.role] || b.role }}</span>
                </div>
              </div>
              <div v-if="stats[b.slug]?.sales_today !== undefined" class="today">
                <div class="small muted">Ventas hoy</div>
                <strong>{{ money(stats[b.slug].sales_today, b.currency) }}</strong>
                <div class="small muted">{{ stats[b.slug].orders_today }} órdenes</div>
              </div>
            </div>

            <div class="addr-box">
              <div class="small muted label">Dirección del negocio (página pública y acceso de trabajadores)</div>
              <AddressList :portal="b.portal" />
            </div>

            <div class="row actions">
              <RouterLink class="btn primary" :to="`/b/${b.slug}`" :style="{ background: b.type_info.color, borderColor: b.type_info.color }">Administrar</RouterLink>
              <RouterLink v-if="['owner', 'admin'].includes(b.role)" class="btn" :to="`/b/${b.slug}/site`">🎨 Diseñar página</RouterLink>
              <a class="btn" :href="b.portal.url" target="_blank" rel="noopener">🌐 Ver página</a>
            </div>
          </article>
        </div>
      </template>
    </main>
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import api from '../api'
import { useAuth } from '../stores/auth'
import { ROLES } from '../modules'
import AddressList from '../components/AddressList.vue'

const auth = useAuth()
const router = useRouter()
const list = ref([])
const stats = ref({})
const loading = ref(true)

const allNotices = computed(() =>
  list.value.flatMap((b) => (stats.value[b.slug]?.notices || []).map((n) => ({ ...n, biz: b }))),
)

function money(v, currency) {
  try {
    return new Intl.NumberFormat('es', { style: 'currency', currency: currency || 'USD' }).format(v || 0)
  } catch {
    return `${currency} ${Number(v || 0).toFixed(2)}`
  }
}

onMounted(async () => {
  try {
    list.value = (await api.get('/businesses')).data
  } finally {
    loading.value = false
  }
  try {
    stats.value = Object.fromEntries((await api.get('/overview')).data.map((o) => [o.slug, o]))
  } catch {
    /* notices are optional */
  }
})

async function logout() {
  await auth.logout()
  router.push('/login')
}
</script>

<style scoped>
.top { padding: .8rem 1.4rem; background: #fff; border-bottom: 1px solid var(--border); }
.brand { font-size: 1.1rem; }
.page { margin: 0 auto; }
.sub { margin: 0; }
.list { grid-template-columns: repeat(auto-fill, minmax(min(100%, 380px), 1fr)); }
.biz { display: flex; flex-direction: column; gap: .9rem; border-top: 5px solid var(--c); }
.head { flex-wrap: nowrap; align-items: flex-start; }
.title { flex: 1; min-width: 0; }
.biz h2 { margin-bottom: .35rem; }
.icon { font-size: 2.3rem; line-height: 1; }
.today { text-align: right; }
.today strong { font-size: 1.15rem; font-variant-numeric: tabular-nums; }
.addr-box { background: var(--surface-2); border: 1px solid var(--border); border-radius: 8px; padding: .6rem .7rem; }
.label { margin-bottom: .35rem; }
.actions { margin-top: auto; }
.notices { margin-bottom: 1rem; }
.notices ul { margin: 0; padding: 0; list-style: none; display: grid; gap: .35rem; }
.notices li { padding: .45rem .7rem; border-radius: 8px; background: #f1f5f9; font-size: .92rem; }
.notices li.warn { background: #fef3c7; }
.notices li.danger { background: #fee2e2; }
.notices li.info { background: #e0f2fe; }
@media (max-width: 480px) { .list { grid-template-columns: 1fr; } }
</style>
