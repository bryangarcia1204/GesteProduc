<template>
  <div class="page">
    <div class="page-head">
      <h1>{{ title }}</h1>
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
            <span v-else class="small">{{ t.status === 'reserved' ? 'Reservada' : 'Libre' }}</span>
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
          <div v-if="pendingCount(o)"><span class="badge warn">Sin marchar · {{ pendingCount(o) }}</span></div>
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

const title = computed(() => (biz.has('tables') ? 'Mesas y órdenes' : biz.has('tabs') ? 'Cuentas abiertas' : 'Órdenes'))
const occupied = computed(() => tables.value.filter((t) => t.open_order).length)
const byArea = computed(() => tables.value.reduce((acc, t) => ((acc[t.area] ||= []).push(t), acc), {}))
const others = computed(() => orders.value.filter((o) => o.type !== 'table'))

async function load() {
  const [t, o] = await Promise.all([biz.has('tables') ? biz.get('tables') : [], biz.get('orders', { status: 'open' })])
  tables.value = t
  orders.value = o
}

const pendingCount = (o) => (o.items || []).filter((i) => i.fired_at === null).length

function since(d) {
  const m = Math.round((Date.now() - new Date(d)) / 60000)
  return m < 60 ? `${m} min` : `${Math.floor(m / 60)} h ${m % 60} min`
}

function openTable(t) {
  if (t.open_order) router.push({ name: 'pos', query: { order: t.open_order.id } })
  else router.push({ name: 'pos', query: { type: 'table', table_id: t.id } })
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
.table-btn:hover { filter: brightness(.97); }
.amount { font-weight: 700; font-variant-numeric: tabular-nums; }
.cards { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 230px), 1fr)); gap: .7rem; }
.ocard { text-decoration: none; display: flex; flex-direction: column; gap: .4rem; }
.oname { font-weight: 600; font-size: 1.05rem; }
</style>
