<template>
  <div class="page">
    <div class="page-head">
      <div>
        <h1>{{ title }}</h1>
        <p v-if="noTables" class="muted small hint">Aquí quedan las órdenes guardadas y los pedidos marchados por cobrar. Toca una para retomarla.</p>
      </div>
      <span class="spacer" />
      <button v-if="biz.has('tabs')" class="btn" @click="newTab">＋ Nueva cuenta</button>
      <RouterLink class="btn primary" :to="{ name: 'pos' }">🧾 Venta rápida</RouterLink>
    </div>

    <section v-if="biz.has('tables')" class="card">
      <div class="row"><h2>Mesas</h2><span class="spacer" /><span class="small muted">{{ occupied }} de {{ tables.length }} ocupadas</span></div>
      <div v-for="(list, area) in byArea" :key="area" class="area">
        <h3 class="muted small">{{ area }}</h3>
        <div class="tables">
          <button v-for="t in list" :key="t.id" class="table-btn" :class="t.open_order ? 'busy' : t.status" @click="openTable(t)">
            <strong>{{ t.name }}</strong>
            <span class="small">{{ t.seats }} 👤</span>
            <span v-if="t.open_order" class="small amount">{{ biz.money(t.open_order.total) }}</span>
            <span v-if="t.open_order" class="small">{{ since(t.open_order.created_at) }}</span>
            <template v-else-if="t.status === 'reserved' && t.reservation">
              <span class="small">Reservada</span>
              <span class="small rname">{{ t.reservation.customer_name }} · {{ hhmm(t.reservation.reserved_at) }}</span>
            </template>
            <span v-else-if="t.status === 'reserved'" class="small">Reservada</span>
            <span v-else-if="t.status === 'out_of_service'" class="small">🚫 Fuera de servicio</span>
            <template v-else>
              <span class="small">Libre</span>
              <span v-if="t.reservation" class="small rhint">Reserva {{ hhmm(t.reservation.reserved_at) }}</span>
            </template>
            <span v-if="t.open_order && !t.open_order.fired_at" class="badge warn">Sin marchar</span>
          </button>
        </div>
      </div>
      <div v-if="!tables.length" class="empty">No hay mesas. Créalas en Configuración.</div>
    </section>

    <section class="card" style="margin-top: 1rem">
      <h2>Órdenes abiertas</h2>
      <div v-if="!others.length" class="empty small">No hay {{ biz.has('tables') ? 'otras ' : '' }}órdenes abiertas</div>
      <div class="cards">
        <RouterLink v-for="o in others" :key="o.id" class="card ocard" :to="{ name: 'pos', query: { order: o.id } }">
          <div class="row"><strong>#{{ o.code }}</strong><span class="spacer" /><span class="badge info">{{ ORDER_TYPES[o.type] }}</span></div>
          <div v-if="pendingCount(o) || o.on_credit || allFired(o)" class="badges">
            <span v-if="pendingCount(o)" class="badge warn">Sin marchar · {{ pendingCount(o) }}</span>
            <span v-if="allFired(o)" class="badge ok">Marchada</span>
            <span v-if="o.on_credit" class="badge info">Por cobrar al cliente{{ o.customer?.name ? ` · ${o.customer.name}` : '' }}</span>
          </div>
          <div class="oname">{{ o.tab_name || o.customer?.name || (o.type === 'delivery' ? 'Para llevar' : 'Mostrador') }}</div>
          <div class="row small muted"><span>{{ o.items.length }} productos · {{ since(o.created_at) }}</span><span class="spacer" /><strong class="amount">{{ biz.money(o.total) }}</strong></div>
        </RouterLink>
      </div>
    </section>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useBusiness } from '../stores/business'
import { attempt } from '../api'
import { ORDER_TYPES } from '../modules'

const biz = useBusiness()
const router = useRouter()
const tables = ref([])
const orders = ref([])
let timer

const noTables = computed(() => !biz.has('tables') && !biz.has('tabs'))
const title = computed(() => (biz.has('tables') ? 'Mesas y órdenes' : biz.has('tabs') ? 'Cuentas abiertas' : 'Órdenes guardadas'))
const occupied = computed(() => tables.value.filter((t) => t.open_order).length)
const byArea = computed(() => tables.value.reduce((acc, t) => ((acc[t.area] ||= []).push(t), acc), {}))
const isAdmin = computed(() => biz.can('owner', 'admin'))
const others = computed(() => orders.value.filter((o) => o.type !== 'table'))

async function load() {
  const [t, o] = await Promise.all([biz.has('tables') ? biz.get('tables') : [], biz.get('orders', { status: 'open' })])
  tables.value = t
  orders.value = o
}

const pendingCount = (o) => (o.items || []).filter((i) => !i.fired_at).length
const allFired = (o) => !!o.items?.length && pendingCount(o) === 0
const hhmm = (d) => new Date(d).toLocaleTimeString('es', { hour: '2-digit', minute: '2-digit', hour12: false })

function since(d) {
  const m = Math.round((Date.now() - new Date(d)) / 60000)
  return m < 60 ? `${m} min` : `${Math.floor(m / 60)} h ${m % 60} min`
}

function openTable(t) {
  if (t.open_order) return router.push({ name: 'pos', query: { order: t.open_order.id } })
  if (t.out_of_service) return alert(`${t.name} está fuera de servicio. Un administrador la puede devolver al servicio en Configuración → Mesas.`)
  const base = { type: 'table', table_id: t.id }
  if (t.reserved_now && t.reservation) {
    const r = t.reservation
    if (confirm(`Mesa reservada para ${r.customer_name} a las ${hhmm(r.reserved_at)}. ¿Sentar a esta reservación ahora?`)) {
      return router.push({ name: 'pos', query: { ...base, reservation_id: r.id } })
    }
    if (isAdmin.value && confirm('¿Abrir la mesa de todos modos?')) {
      return router.push({ name: 'pos', query: { ...base, force_reservation: '1' } })
    }
    return
  }
  router.push({ name: 'pos', query: base })
}

async function newTab() {
  const name = prompt('Nombre de la cuenta (cliente):')
  if (!name?.trim()) return
  const r = await attempt(() => biz.post('orders', { type: 'tab', tab_name: name.trim(), items: [] }))
  if (r) router.push({ name: 'pos', query: { order: r.id } })
}

onMounted(() => { load(); timer = setInterval(load, 15000) })
onBeforeUnmount(() => clearInterval(timer))
</script>

<style scoped>
.area { margin-top: .8rem; }
.tables { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 120px), 1fr)); gap: .6rem; }
.table-btn { display: flex; flex-direction: column; gap: .2rem; align-items: flex-start; padding: .8rem; border-radius: 12px; border: 2px solid #bbf7d0; background: #f0fdf4; cursor: pointer; font: inherit; text-align: left; min-height: 96px; }
.table-btn.busy { border-color: color-mix(in srgb, var(--accent) 60%, white); background: color-mix(in srgb, var(--accent) 10%, white); }
.table-btn.reserved { border-color: #fde68a; background: #fffbeb; }
.table-btn.out_of_service { border-color: #cbd5e1; background: #f1f5f9; color: #64748b; cursor: not-allowed; }
.rname { font-weight: 600; overflow-wrap: anywhere; }
.rhint { color: #b45309; }
.badges { display: flex; flex-wrap: wrap; gap: .3rem; }
.hint { margin: .15rem 0 0; }
.table-btn:hover { filter: brightness(.97); }
.amount { font-weight: 700; font-variant-numeric: tabular-nums; }
.cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 230px), 1fr)); gap: .7rem; }
.ocard { text-decoration: none; display: flex; flex-direction: column; gap: .4rem; }
.oname { font-weight: 600; font-size: 1.05rem; }
</style>
