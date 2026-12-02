<template>
  <div class="pos">
    <!-- Catalog -->
    <section class="catalog">
      <div class="row search">
        <input ref="searchInput" v-model="search" :placeholder="biz.has('barcode') ? 'Buscar o escanear código de barras…' : 'Buscar producto…'" @keydown.enter.prevent="onEnter" />
      </div>
      <div class="tabs">
        <button class="tab" :class="{ active: !category }" @click="category = null">Todos</button>
        <button v-for="c in categories" :key="c.id" class="tab" :class="{ active: category === c.id }" @click="category = c.id">{{ c.name }}</button>
      </div>
      <div class="products">
        <button v-for="p in filtered" :key="p.id" class="prod" :style="{ '--c': p.category?.color || '#94a3b8' }"
                :disabled="p.track_stock && p.stock <= 0" @click="add(p)">
          <span class="pname">{{ p.name }}</span>
          <span class="row small">
            <strong>{{ biz.money(p.price) }}</strong>
            <span class="spacer" />
            <span v-if="p.track_stock" :class="p.stock <= p.min_stock ? 'low' : 'muted'">{{ +p.stock }}</span>
            <span v-if="p.send_to_kitchen && biz.has('kitchen')" title="Se envía a preparación">🔥</span>
          </span>
        </button>
        <div v-if="!filtered.length" class="empty">Sin productos</div>
      </div>
    </section>

    <!-- Ticket -->
    <section class="ticket card">
      <div class="row">
        <h2 v-if="order">Orden #{{ order.code }}</h2>
        <h2 v-else>Nueva venta</h2>
        <span class="spacer" />
        <RouterLink v-if="order && biz.has('orders')" class="btn sm" :to="{ name: 'orders' }">← Órdenes</RouterLink>
      </div>

      <div v-if="order" class="small muted meta">
        {{ ORDER_TYPES[order.type] }}<template v-if="order.table"> · {{ order.table.name }}</template><template v-if="order.tab_name"> · {{ order.tab_name }}</template>
      </div>
      <div v-else class="grid meta">
        <div class="tabs">
          <button v-for="t in orderTypes" :key="t" class="tab" :class="{ active: type === t }" @click="type = t">{{ ORDER_TYPES[t] }}</button>
        </div>
        <select v-if="type === 'table'" v-model="tableId">
          <option :value="null" disabled>Selecciona una mesa…</option>
          <option v-for="t in freeTables" :key="t.id" :value="t.id">{{ t.name }} ({{ t.area }})</option>
        </select>
        <input v-if="type === 'tab'" v-model="tabName" placeholder="Nombre de la cuenta (cliente)" />
      </div>
      <select v-if="biz.has('customers')" v-model="customerId" class="meta">
        <option :value="null">Cliente: consumidor final</option>
        <option v-for="c in customers" :key="c.id" :value="c.id">{{ c.name }}{{ c.balance > 0 ? ` (debe ${biz.money(c.balance)})` : '' }}</option>
      </select>

      <div class="lines">
        <div v-for="it in order?.items || []" :key="'o' + it.id" class="line">
          <div class="lname">
            {{ it.name }}
            <span v-if="it.kitchen_status" class="badge" :class="kitchenBadge[it.kitchen_status]">{{ kitchenText[it.kitchen_status] }}</span>
            <div v-if="it.notes" class="small muted">{{ it.notes }}</div>
          </div>
          <div class="qty">
            <button class="btn sm" @click="changeExisting(it, -1)">−</button>
            <span>{{ +it.quantity }}</span>
            <button class="btn sm" @click="changeExisting(it, 1)">＋</button>
          </div>
          <div class="num">{{ biz.money(it.total) }}</div>
        </div>
        <div v-if="order && cart.length" class="sep small muted">Por agregar</div>
        <div v-for="(it, i) in cart" :key="'c' + i" class="line new">
          <div class="lname">
            {{ it.product.name }}
            <input v-model="it.notes" class="note" placeholder="Nota (sin hielo, término…)" />
          </div>
          <div class="qty">
            <button class="btn sm" @click="changeCart(i, -1)">−</button>
            <span>{{ it.quantity }}</span>
            <button class="btn sm" @click="changeCart(i, 1)">＋</button>
          </div>
          <div class="num">{{ biz.money(it.product.price * it.quantity) }}</div>
        </div>
        <div v-if="!cart.length && !order?.items?.length" class="empty small">Toca un producto para agregarlo</div>
      </div>

      <div class="totals">
        <div class="row"><span>Subtotal</span><span class="spacer" /><span class="num">{{ biz.money(subtotal) }}</span></div>
        <div v-if="order?.discount" class="row muted"><span>Descuento</span><span class="spacer" /><span class="num">−{{ biz.money(order.discount) }}</span></div>
        <div class="row total"><span>Total</span><span class="spacer" /><span class="num">{{ biz.money(total) }}</span></div>
      </div>

      <div v-if="canPay && cashOpen === false" class="small warnbox">
        Caja cerrada. <RouterLink :to="{ name: 'cash' }">Abrir caja</RouterLink> para cobrar.
      </div>

      <div class="actions grid">
        <template v-if="order">
          <button v-if="cart.length" class="btn primary lg" :disabled="busy" @click="sendItems">Enviar {{ cart.length }} producto(s)</button>
          <div class="row">
            <button class="btn danger" :disabled="busy" @click="cancelOrder">Anular</button>
            <span class="spacer" />
            <button v-if="canPay" class="btn ok lg" :disabled="busy || !total || cashOpen === false" @click="openPay">Cobrar {{ biz.money(total) }}</button>
          </div>
        </template>
        <template v-else>
          <button v-if="type !== 'counter' || !canPay" class="btn primary lg" :disabled="busy || !cart.length" @click="saveOrder">
            {{ saveLabel }}
          </button>
          <div class="row">
            <button class="btn" :disabled="!cart.length" @click="cart = []">Vaciar</button>
            <span class="spacer" />
            <button v-if="canPay" class="btn ok lg" :disabled="busy || !cart.length || cashOpen === false" @click="openPay">Cobrar {{ biz.money(total) }}</button>
          </div>
        </template>
      </div>
    </section>

    <!-- Payment -->
    <Modal :open="payOpen" title="Cobrar" @close="payOpen = false">
      <div class="paytotal">{{ biz.money(payTotal) }}</div>
      <div class="methods">
        <button v-for="(label, m) in payMethods" :key="m" class="btn" :class="{ primary: pay.method === m }" @click="pay.method = m">{{ label }}</button>
      </div>
      <div class="form-grid" style="margin-top: 1rem">
        <label class="field">Descuento<input v-model.number="pay.discount" type="number" min="0" step="0.01" /></label>
        <label v-if="pay.method === 'cash'" class="field">Recibido<input ref="receivedInput" v-model.number="pay.received" type="number" min="0" step="0.01" /></label>
      </div>
      <div v-if="pay.method === 'cash'" class="quick row">
        <button v-for="q in quickAmounts" :key="q" class="btn sm" @click="pay.received = q">{{ biz.money(q) }}</button>
      </div>
      <div v-if="pay.method === 'cash' && pay.received >= payTotal" class="change">Cambio: <strong>{{ biz.money(pay.received - payTotal) }}</strong></div>
      <p v-if="pay.method === 'credit' && !customerId" class="small" style="color: var(--danger)">Selecciona un cliente en el ticket para vender a crédito.</p>
      <template #footer>
        <button class="btn" @click="payOpen = false">Cancelar</button>
        <button class="btn ok lg" :disabled="busy || (pay.method === 'cash' && pay.received < payTotal) || (pay.method === 'credit' && !customerId)" @click="confirmPay">Confirmar pago</button>
      </template>
    </Modal>
  </div>
</template>

<script setup>
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useBusiness } from '../stores/business'
import { attempt } from '../api'
import { toast } from '../composables/toast'
import { ORDER_TYPES, PAY_METHODS } from '../modules'
import Modal from '../components/Modal.vue'

const biz = useBusiness()
const route = useRoute()
const router = useRouter()

const products = ref([])
const categories = ref([])
const customers = ref([])
const tables = ref([])
const search = ref('')
const category = ref(null)
const cart = ref([])
const order = ref(null)
const type = ref(route.query.type || 'counter')
const tableId = ref(route.query.table_id ? Number(route.query.table_id) : null)
const tabName = ref('')
const customerId = ref(null)
const busy = ref(false)
const cashOpen = ref(null)
const payOpen = ref(false)
const pay = reactive({ method: 'cash', received: 0, discount: 0 })
const searchInput = ref()
const receivedInput = ref()

const kitchenText = { pending: 'Pendiente', preparing: 'Preparando', ready: 'Listo', served: 'Servido' }
const kitchenBadge = { pending: 'warn', preparing: 'info', ready: 'ok', served: '' }

const canPay = computed(() => biz.can('owner', 'admin', 'cajero'))
const orderTypes = computed(() => ['counter', ...(biz.has('tables') ? ['table'] : []), ...(biz.has('tabs') ? ['tab'] : []), 'delivery'])
const freeTables = computed(() => tables.value.filter((t) => !t.open_order))
const payMethods = computed(() => {
  const m = { ...PAY_METHODS }
  if (!biz.has('customers')) delete m.credit
  return m
})
const saveLabel = computed(() => ({ table: 'Abrir mesa y enviar', tab: 'Abrir cuenta', delivery: 'Guardar pedido', counter: 'Guardar orden' })[type.value])

const filtered = computed(() => {
  const s = search.value.trim().toLowerCase()
  return products.value.filter((p) =>
    (!category.value || p.category_id === category.value) &&
    (!s || p.name.toLowerCase().includes(s) || (p.barcode || '').includes(s)))
})
const cartTotal = computed(() => cart.value.reduce((a, i) => a + i.product.price * i.quantity, 0))
const subtotal = computed(() => (order.value?.subtotal || 0) + cartTotal.value)
const total = computed(() => Math.max(0, subtotal.value - (order.value?.discount || 0)))
const payTotal = computed(() => Math.max(0, subtotal.value - (pay.discount || 0)))
const quickAmounts = computed(() => {
  const t = payTotal.value
  return [...new Set([Math.ceil(t), Math.ceil(t / 5) * 5, Math.ceil(t / 10) * 10, Math.ceil(t / 20) * 20, Math.ceil(t / 50) * 50])].filter((v) => v >= t).slice(0, 5)
})

watch(customerId, async (v) => {
  if (order.value && v !== order.value.customer_id) {
    order.value = await biz.put(`orders/${order.value.id}`, { customer_id: v })
  }
})

onMounted(async () => {
  const jobs = [biz.get('products', { active_only: 1 }), biz.get('categories')]
  jobs.push(biz.has('customers') ? biz.get('customers') : Promise.resolve([]))
  jobs.push(biz.has('tables') ? biz.get('tables') : Promise.resolve([]))
  jobs.push(canPay.value ? biz.get('cash/current') : Promise.resolve({ session: true }))
  ;[products.value, categories.value, customers.value, tables.value] = await Promise.all(jobs.slice(0, 4))
  cashOpen.value = !!(await jobs[4]).session
  if (route.query.order) {
    order.value = await biz.get(`orders/${route.query.order}`)
    customerId.value = order.value.customer_id
    if (order.value.status !== 'open') {
      toast('La orden ya está cerrada', 'info')
      order.value = null
      router.replace({ name: 'pos' })
    }
  }
  searchInput.value?.focus()
})

function add(p) {
  if (p.track_stock && p.stock <= 0) return
  const existing = cart.value.find((i) => i.product.id === p.id && !i.notes)
  if (existing) existing.quantity++
  else cart.value.push({ product: p, quantity: 1, notes: '' })
}

async function onEnter() {
  const code = search.value.trim()
  if (!code) return
  let p = products.value.find((x) => x.barcode === code)
  if (!p && biz.has('barcode') && /^\d{4,}$/.test(code)) {
    p = await biz.get(`products/barcode/${code}`).catch(() => null)
  }
  if (!p && filtered.value.length === 1) p = filtered.value[0]
  if (p) {
    add(p)
    search.value = ''
  } else toast('Producto no encontrado', 'error')
}

function changeCart(i, d) {
  cart.value[i].quantity += d
  if (cart.value[i].quantity <= 0) cart.value.splice(i, 1)
}

async function changeExisting(it, d) {
  const q = +it.quantity + d
  const r = await attempt(() => (q <= 0
    ? biz.del(`orders/${order.value.id}/items/${it.id}`)
    : biz.put(`orders/${order.value.id}/items/${it.id}`, { quantity: q })))
  if (r) order.value = r
}

const itemsPayload = () => cart.value.map((i) => ({ product_id: i.product.id, quantity: i.quantity, notes: i.notes || null }))

function newOrderPayload() {
  return {
    type: type.value,
    table_id: type.value === 'table' ? tableId.value : null,
    tab_name: type.value === 'tab' ? tabName.value : null,
    customer_id: customerId.value,
    items: itemsPayload(),
  }
}

async function saveOrder() {
  if (type.value === 'table' && !tableId.value) return toast('Selecciona una mesa', 'error')
  if (type.value === 'tab' && !tabName.value.trim()) return toast('Escribe el nombre de la cuenta', 'error')
  busy.value = true
  const r = await attempt(() => biz.post('orders', newOrderPayload()), 'Orden guardada')
  busy.value = false
  if (r) {
    cart.value = []
    router.push(biz.has('orders') ? { name: 'orders' } : { name: 'pos', query: { order: r.id } })
  }
}

async function sendItems() {
  busy.value = true
  const r = await attempt(() => biz.post(`orders/${order.value.id}/items`, { items: itemsPayload() }), 'Productos enviados')
  busy.value = false
  if (r) { order.value = r; cart.value = [] }
}

async function cancelOrder() {
  if (!confirm('¿Anular esta orden?')) return
  const r = await attempt(() => biz.post(`orders/${order.value.id}/cancel`), 'Orden anulada')
  if (r) router.push({ name: 'orders' })
}

function openPay() {
  pay.method = 'cash'
  pay.discount = order.value?.discount || 0
  pay.received = Math.ceil(payTotal.value * 100) / 100
  payOpen.value = true
  nextTick(() => receivedInput.value?.select())
}

async function confirmPay() {
  busy.value = true
  const payData = { payment_method: pay.method, amount_received: pay.method === 'cash' ? pay.received : null, discount: pay.discount || 0, customer_id: customerId.value }
  let r
  if (order.value) {
    if (cart.value.length) {
      const o = await attempt(() => biz.post(`orders/${order.value.id}/items`, { items: itemsPayload() }))
      if (!o) { busy.value = false; return }
      cart.value = []
    }
    r = await attempt(() => biz.post(`orders/${order.value.id}/pay`, payData))
  } else {
    if (type.value === 'table' && !tableId.value) { busy.value = false; return toast('Selecciona una mesa', 'error') }
    r = await attempt(() => biz.post('orders', { ...newOrderPayload(), pay: payData }))
  }
  busy.value = false
  if (!r) return
  payOpen.value = false
  const change = pay.method === 'cash' ? pay.received - r.total : 0
  toast(`Venta #${r.code} cobrada${change > 0 ? ` · Cambio ${biz.money(change)}` : ''}`, 'ok', 5000)
  cart.value = []
  customerId.value = null
  products.value = await biz.get('products', { active_only: 1 })
  if (biz.has('customers')) customers.value = await biz.get('customers')
  if (order.value) router.push(biz.has('orders') ? { name: 'orders' } : { name: 'pos' })
}
</script>

<style scoped>
.pos { display: grid; grid-template-columns: minmax(0, 1fr) 400px; gap: 1rem; padding: 1rem; height: 100vh; }
.catalog { display: flex; flex-direction: column; gap: .7rem; min-height: 0; }
.search input { font-size: 1.05rem; padding: .7rem .9rem; }
.products { flex: 1; overflow-y: auto; display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 150px), 1fr)); gap: .6rem; align-content: start; padding-bottom: 1rem; }
.prod { display: flex; flex-direction: column; justify-content: space-between; gap: .5rem; min-height: 88px; padding: .7rem; text-align: left; font: inherit; background: #fff; border: 1px solid var(--border); border-top: 4px solid var(--c); border-radius: 10px; cursor: pointer; transition: transform .1s; }
.prod:hover:not(:disabled) { transform: translateY(-2px); box-shadow: var(--shadow); }
.prod:active:not(:disabled) { transform: scale(.97); }
.prod:disabled { opacity: .45; cursor: not-allowed; }
.pname { font-weight: 600; }
.low { color: var(--danger); font-weight: 600; }
.ticket { display: flex; flex-direction: column; min-height: 0; }
.meta { margin-bottom: .6rem; }
.lines { flex: 1; overflow-y: auto; border-top: 1px solid var(--border); border-bottom: 1px solid var(--border); padding: .3rem 0; }
.line { display: grid; grid-template-columns: minmax(0, 1fr) auto 80px; gap: .5rem; align-items: center; padding: .45rem 0; border-bottom: 1px dashed var(--border); }
.line.new { background: #f0f9ff; margin: 0 -.5rem; padding: .45rem .5rem; }
.lname { font-size: .92rem; }
.note { margin-top: .3rem; padding: .25rem .4rem; font-size: .8rem; }
.qty { display: flex; align-items: center; gap: .35rem; }
.qty span { min-width: 1.6rem; text-align: center; font-variant-numeric: tabular-nums; }
.sep { padding: .4rem 0 .2rem; }
.totals { padding: .6rem 0; }
.total { font-size: 1.35rem; font-weight: 700; }
.actions { gap: .5rem; }
.warnbox { background: #fffbeb; border: 1px solid #fde68a; padding: .5rem; border-radius: 8px; margin-bottom: .5rem; }
.paytotal { font-size: 2.2rem; font-weight: 800; text-align: center; margin-bottom: 1rem; }
.methods { display: grid; grid-template-columns: repeat(auto-fit, minmax(100px, 1fr)); gap: .4rem; }
.quick { margin-top: .6rem; }
.change { margin-top: .8rem; font-size: 1.2rem; text-align: center; }
@media (max-width: 1000px) { .pos { grid-template-columns: minmax(0, 1fr); height: auto; } .ticket { min-height: 420px; } }
</style>
