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
        <RouterLink v-if="biz.has('orders')" class="btn sm" :to="{ name: 'orders' }" title="Órdenes guardadas y marchadas por cobrar">{{ order ? '← ' : '' }}Guardadas ({{ savedCount }})</RouterLink>
      </div>

      <div v-if="order" class="small muted meta">
        {{ ORDER_TYPES[order.type] }}<template v-if="order.table"> · {{ order.table.name }}</template><template v-if="order.tab_name"> · {{ order.tab_name }}</template><template v-if="seatedName"> · Reserva de {{ seatedName }}</template>
      </div>
      <div v-else class="grid meta">
        <div class="tabs">
          <button v-for="t in orderTypes" :key="t" class="tab" :class="{ active: type === t }" @click="type = t">{{ ORDER_TYPES[t] }}</button>
        </div>
        <select v-if="type === 'table'" v-model="tableId">
          <option :value="null" disabled>Selecciona una mesa…</option>
          <option v-for="t in freeTables" :key="t.id" :value="t.id">{{ t.name }} ({{ t.area }}){{ t.reserved_now ? ' · reservada' : '' }}</option>
        </select>
        <div v-if="type === 'table' && seatedName" class="small muted">Sentando la reservación de {{ seatedName }}</div>
        <input v-if="type === 'tab'" v-model="tabName" placeholder="Nombre de la cuenta (cliente)" />
      </div>
      <select v-if="biz.has('customers')" v-model="customerId" class="meta">
        <option :value="null">Cliente: consumidor final</option>
        <option v-for="c in customers" :key="c.id" :value="c.id">{{ c.name }}{{ c.balance > 0 ? ` (debe ${biz.money(c.balance)})` : '' }}</option>
      </select>
      <div v-if="creditHint" class="small creditbox meta">{{ creditHint }}</div>
      <div v-if="order?.on_credit" class="small creditbox meta">
        Pedido por cobrar al cliente<template v-if="order.customer?.name || selectedCustomer"> {{ order.customer?.name || selectedCustomer.name }}</template><template v-if="order.credit_amount"> · {{ biz.money(order.credit_amount) }}</template>
      </div>

      <div class="lines">
        <div v-for="it in order?.items || []" :key="'o' + it.id" class="line">
          <div class="lname">
            {{ it.name }}
            <span class="badge" :class="it.fired_at ? 'ok' : 'warn'">{{ it.fired_at ? 'Marchado' : 'Sin marchar' }}</span>
            <span v-if="it.kitchen_status && it.kitchen_status !== 'draft'" class="badge" :class="kitchenBadge[it.kitchen_status]">{{ kitchenText[it.kitchen_status] }}</span>
            <div v-if="it.notes" class="small muted">{{ it.notes }}</div>
          </div>
          <div v-if="it.fired_at" class="qty locked" title="Marchado: la cantidad ya no se puede cambiar">
            <span>🔒 {{ +it.quantity }}</span>
          </div>
          <div v-else class="qty">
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
          <template v-if="cart.length">
            <button class="btn primary lg" :disabled="busy" @click="sendItems(true)">Marchar {{ cart.length + unfiredSaved }} producto(s)</button>
            <button class="btn" :disabled="busy" @click="sendItems(false)">Guardar sin marchar</button>
          </template>
          <button v-else-if="pendingSaved" class="btn primary lg" :disabled="busy" @click="fireOrder">Marchar pedido</button>
          <div v-if="cart.length || pendingSaved" class="small muted">Marchar envía el pedido y descuenta el inventario.</div>
          <div class="row">
            <button class="btn danger" :disabled="busy" @click="openCancel">Anular</button>
            <span class="spacer" />
            <button v-if="canPay" class="btn ok lg" :disabled="busy || !total || cashOpen === false" @click="openPay">Cobrar {{ biz.money(total) }}</button>
          </div>
        </template>
        <template v-else>
          <template v-if="type !== 'counter' || !canPay">
            <button class="btn primary lg" :disabled="busy || !cart.length" @click="saveOrder(true)">{{ saveLabel }}</button>
            <button class="btn" :disabled="busy || !cart.length" @click="saveOrder(false)">Guardar sin marchar</button>
            <div class="small muted">Marchar envía el pedido y descuenta el inventario.</div>
          </template>
          <div class="row">
            <button class="btn" :disabled="!cart.length" @click="cart = []">Vaciar</button>
            <span class="spacer" />
            <button v-if="canPay" class="btn ok lg" :disabled="busy || !cart.length || cashOpen === false" @click="openPay">Cobrar {{ biz.money(total) }}</button>
          </div>
        </template>
      </div>
    </section>

    <!-- Cancel -->
    <Modal :open="cancel.open" title="Anular orden" @close="cancel.open = false">
      <template v-if="firedItems.length">
        <div class="small warnbox" :class="{ soft: !chargedItems.length }">
          <strong>Esta orden ya tiene productos marchados.</strong>
          <ul class="breakdown">
            <li v-if="releasedItems.length">{{ releasedItems.length }} sin empezar (se devuelven al inventario, sin cargo)</li>
            <li v-if="meremaItems.length">{{ meremaItems.length }} en preparación/listos (merma, sin cargo)</li>
            <li v-if="chargedItems.length">{{ chargedItems.length }} entregados o de estante (se cobran al trabajador: <strong>{{ biz.money(chargedValue) }}</strong>)</li>
          </ul>
        </div>
        <div class="form-grid">
          <label class="field">Motivo
            <input v-model="cancel.reason" placeholder="¿Por qué se anula?" />
          </label>
          <label v-if="isAdmin && chargedItems.length" class="field">Responsable
            <select v-model="cancel.responsible" :disabled="cancel.waive">
              <option v-for="m in members" :key="m.id" :value="m.id">{{ m.name }}</option>
            </select>
          </label>
        </div>
        <label v-if="isAdmin && chargedItems.length" class="small waive">
          <input v-model="cancel.waive" type="checkbox" />
          Anular sin cargo (no fue culpa del trabajador; se registra como merma)
        </label>
      </template>
      <p v-else>¿Anular la orden #{{ order?.code }}? Aún no se ha marchado nada, no tiene costo.</p>
      <p v-if="order?.on_credit" class="small warnbox">Se anulará también la deuda de {{ order.customer?.name || selectedCustomer?.name || 'el cliente' }}; la pérdida se carga al responsable.</p>
      <template #footer>
        <button class="btn" @click="cancel.open = false">Volver</button>
        <button class="btn danger" :disabled="busy || (firedItems.length && !cancel.reason.trim())" @click="confirmCancel">Anular orden</button>
      </template>
    </Modal>

    <!-- Payment -->
    <Modal :open="payOpen" title="Cobrar" @close="payOpen = false">
      <div class="paytotal">{{ biz.money(payTotal) }}</div>
      <div class="methods">
        <button v-for="(label, m) in payMethods" :key="m" class="btn" :class="{ primary: pay.method === m }" :disabled="!!methodHint(m)" :title="methodHint(m)" @click="pay.method = m">{{ label }}</button>
      </div>
      <p v-for="m in ['fund', 'credit']" :key="m" v-show="payMethods[m] && methodHint(m)" class="small muted" style="margin: .4rem 0 0">{{ payMethods[m] }}: {{ methodHint(m) }}</p>
      <div v-if="payFundUsed > 0" class="small creditbox" style="margin-top: .8rem">Ya pagado con saldo a favor: <strong>{{ biz.money(payFundUsed) }}</strong> — por cobrar: <strong>{{ biz.money(amountDue) }}</strong></div>
      <div v-if="payCustomer && biz.has('customers')" class="small muted" style="margin-top: .5rem">Saldo a favor de {{ payCustomer.name }}: {{ biz.money(payCustomer.fund || 0) }}</div>
      <p v-if="pay.method === 'fund' && payCustomer && !fundCovers" class="small" style="color: var(--danger)">El saldo a favor ({{ biz.money(payCustomer.fund || 0) }}) no cubre lo que falta por cobrar ({{ biz.money(amountDue) }}).</p>
      <div class="form-grid" style="margin-top: 1rem">
        <label class="field">Descuento
          <input v-model.number="pay.discount" type="number" min="0" step="0.01" :disabled="!isAdmin" />
          <span v-if="!isAdmin" class="muted small">Solo el dueño o un administrador puede dar descuentos</span>
        </label>
        <label v-if="pay.method === 'cash'" class="field">Recibido<input ref="receivedInput" v-model.number="pay.received" type="number" min="0" step="0.01" /></label>
      </div>
      <div v-if="pay.method === 'cash'" class="quick row">
        <button v-for="q in quickAmounts" :key="q" class="btn sm" @click="pay.received = q">{{ biz.money(q) }}</button>
      </div>
      <div v-if="pay.method === 'cash' && pay.received >= amountDue" class="change">Cambio: <strong>{{ biz.money(pay.received - amountDue) }}</strong></div>
      <p v-if="pay.method === 'credit' && !customerId" class="small" style="color: var(--danger)">Selecciona un cliente en el ticket para vender a crédito.</p>
      <template #footer>
        <button class="btn" @click="payOpen = false">Cancelar</button>
        <button class="btn ok lg" :disabled="busy || (pay.method === 'cash' && pay.received < amountDue) || (pay.method === 'credit' && !customerId) || (pay.method === 'fund' && (!customerId || !fundCovers))" @click="confirmPay">Confirmar pago</button>
      </template>
    </Modal>
  </div>
</template>

<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue'
import { onBeforeRouteLeave, useRoute, useRouter } from 'vue-router'
import { useBusiness } from '../stores/business'
import api, { attempt } from '../api'
import { useAuth } from '../stores/auth'
import { toast } from '../composables/toast'
import { ORDER_TYPES, PAY_METHODS } from '../modules'
import Modal from '../components/Modal.vue'

const biz = useBusiness()
const auth = useAuth()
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
const members = ref([])
const savedCount = ref(0)
const reservationId = route.query.reservation_id ? Number(route.query.reservation_id) : null
const forceReservation = route.query.force_reservation === '1' || route.query.force_reservation === 'true'
const cancel = reactive({ open: false, reason: '', responsible: null, waive: false })

const kitchenText = { pending: 'Pendiente', preparing: 'Preparando', ready: 'Listo', served: 'Servido' }
const kitchenBadge = { pending: 'warn', preparing: 'info', ready: 'ok', served: '' }

const isAdmin = computed(() => biz.can('owner', 'admin'))
const unfiredSaved = computed(() => (order.value?.items || []).filter((i) => !i.fired_at).length)
const pendingSaved = computed(() => unfiredSaved.value > 0)
const firedItems = computed(() => (order.value?.items || []).filter((i) => i.fired_at))
// Marchadas: sin empezar -> vuelven al inventario; preparando/listo -> merma; servido o de estante -> se cobra
const releasedItems = computed(() => firedItems.value.filter((i) => ['draft', 'pending'].includes(i.kitchen_status)))
const meremaItems = computed(() => firedItems.value.filter((i) => ['preparing', 'ready'].includes(i.kitchen_status)))
const chargedItems = computed(() => firedItems.value.filter((i) => !['draft', 'pending', 'preparing', 'ready'].includes(i.kitchen_status)))
const chargedValue = computed(() => chargedItems.value.reduce((a, i) => a + Number(i.total || 0), 0))
const selectedCustomer = computed(() => customers.value.find((c) => c.id === customerId.value) || null)
const creditHint = computed(() => {
  const c = selectedCustomer.value
  if (!c || (order.value ? order.value.type : type.value) === 'table') return ''
  const fund = Number(c.fund || 0)
  const limit = Number(c.credit_limit || 0)
  if (limit <= 0 && fund <= 0) return 'Sin crédito: solo se puede cobrar en el momento o con saldo a favor'
  if (limit <= 0) return `Saldo a favor: ${biz.money(fund)} · Sin crédito`
  return `Saldo a favor: ${biz.money(fund)} · Crédito disponible: ${biz.money(limit)} − ${biz.money(c.balance || 0)}`
})
// customer of the payment: the order's (fresh fund after a marcha) or the one picked in the list
const payCustomer = computed(() => (order.value?.customer && order.value.customer_id === customerId.value ? order.value.customer : null) || selectedCustomer.value)
const payFundUsed = computed(() => Number(order.value?.fund_used || 0))
const amountDue = computed(() => Math.max(0, Math.round((payTotal.value - payFundUsed.value) * 100) / 100))
const fundCovers = computed(() => Number(payCustomer.value?.fund || 0) + 0.0001 >= amountDue.value)
// empty string = method usable; otherwise why it is disabled
function methodHint(m) {
  const c = payCustomer.value
  if (m === 'fund') {
    if (!c) return 'selecciona un cliente en el ticket'
    return ''
  }
  if (m === 'credit') {
    if (!c) return 'selecciona un cliente en el ticket'
    const available = Number(c.credit_limit || 0) > Number(c.balance || 0)
    if (!available && Number(c.fund || 0) <= 0 && !order.value?.on_credit) return 'el cliente no tiene crédito disponible ni saldo a favor'
  }
  return ''
}
// reservation being seated (new table order opened from Órdenes)
const seatedName = computed(() => {
  if (!reservationId) return ''
  const r = tables.value.find((t) => t.reservation?.id === reservationId)?.reservation
  return r?.customer_name || ''
})
const hasUnsaved = computed(() => cart.value.length > 0)
const canPay = computed(() => biz.can('owner', 'admin', 'cajero'))
const orderTypes = computed(() => ['counter', ...(biz.has('tables') ? ['table'] : []), ...(biz.has('tabs') ? ['tab'] : []), 'delivery'])
const freeTables = computed(() => tables.value.filter((t) => !t.open_order))
const payMethods = computed(() => {
  const m = { ...PAY_METHODS }
  if (!biz.has('customers')) { delete m.credit; delete m.fund }
  return m
})
const saveLabel = computed(() => ({ table: 'Abrir mesa y marchar', tab: 'Marchar pedido', delivery: 'Marchar pedido', counter: 'Marchar pedido' })[type.value])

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

watch([customerId, payCustomer], () => {
  if (payOpen.value && methodHint(pay.method)) pay.method = 'cash'
})

watch(customerId, async (v) => {
  if (order.value && v !== order.value.customer_id) {
    const r = await attempt(() => biz.put(`orders/${order.value.id}`, { customer_id: v }))
    if (r) order.value = r
    else if (order.value) customerId.value = order.value.customer_id // refused: keep the order's customer
  }
})

const confirmLeave = 'Tienes productos sin guardar en el carrito. Si sales se perderán. ¿Salir de todos modos?'
function onBeforeUnload(e) {
  if (!hasUnsaved.value) return
  e.preventDefault()
  e.returnValue = ''
}
onBeforeRouteLeave(() => {
  if (hasUnsaved.value && !confirm(confirmLeave)) return false
})
onBeforeUnmount(() => window.removeEventListener('beforeunload', onBeforeUnload))

async function loadSaved() {
  if (!biz.has('orders')) return
  const list = await biz.get('orders', { status: 'open' }).catch(() => null)
  if (list) savedCount.value = list.length
}

onMounted(async () => {
  window.addEventListener('beforeunload', onBeforeUnload)
  loadSaved()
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
    } else if (route.query.pay === '1') {
      // coming from "cobrar" (customer credit): open the payment modal; with the register closed the warning stays
      router.replace({ name: 'pos', query: { order: order.value.id } })
      if (canPay.value && cashOpen.value && Number(order.value.total) > 0) openPay()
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
    ...(type.value === 'table' && reservationId && tableId.value === Number(route.query.table_id) ? { reservation_id: reservationId } : {}),
    ...(type.value === 'table' && forceReservation && isAdmin.value ? { force_reservation: true } : {}),
  }
}

async function refreshProducts() {
  products.value = await biz.get('products', { active_only: 1 })
}

async function saveOrder(fire = false) {
  if (type.value === 'table' && !tableId.value) return toast('Selecciona una mesa', 'error')
  if (type.value === 'tab' && !tabName.value.trim()) return toast('Escribe el nombre de la cuenta', 'error')
  busy.value = true
  const r = await attempt(() => biz.post('orders', { ...newOrderPayload(), ...(fire ? { fire: true } : {}) }), fire ? 'Orden marchada' : 'Orden guardada')
  busy.value = false
  if (r) {
    cart.value = []
    if (fire) refreshProducts()
    loadSaved()
    router.push(biz.has('orders') ? { name: 'orders' } : { name: 'pos', query: { order: r.id } })
  }
}

async function sendItems(fire = false) {
  busy.value = true
  const r = await attempt(() => biz.post(`orders/${order.value.id}/items`, { items: itemsPayload(), ...(fire ? { fire: true } : {}) }), fire ? 'Productos marchados' : 'Productos guardados')
  busy.value = false
  if (r) {
    order.value = r
    cart.value = []
    if (fire) refreshProducts()
    loadSaved()
  } else await resyncOrder()
}

// after a refused request (e.g. over the credit limit) the server rolled back: reload so the screen matches it
async function resyncOrder() {
  if (!order.value) return
  const fresh = await biz.get(`orders/${order.value.id}`).catch(() => null)
  if (fresh) order.value = fresh
}

async function fireOrder() {
  busy.value = true
  const r = await attempt(() => biz.post(`orders/${order.value.id}/fire`), 'Pedido marchado')
  busy.value = false
  if (r) {
    order.value = r
    refreshProducts()
    loadSaved()
  } else await resyncOrder()
}

async function openCancel() {
  // the kitchen may have moved lines since the order was loaded: classify with fresh states
  order.value = await biz.get(`orders/${order.value.id}`).catch(() => order.value)
  cancel.reason = ''
  cancel.waive = false
  cancel.responsible = auth.user?.id ?? null
  cancel.open = true
  if (isAdmin.value && !members.value.length) {
    members.value = await api.get(`/businesses/${biz.slug}/members`).then((r) => r.data).catch(() => [])
  }
}

async function confirmCancel() {
  const hasFired = firedItems.value.length > 0
  if (hasFired && !cancel.reason.trim()) return toast('Escribe el motivo de la anulación', 'error')
  const body = { reason: cancel.reason.trim() || null }
  if (isAdmin.value && chargedItems.value.length) {
    if (cancel.waive) body.waive = true
    else if (cancel.responsible) body.responsible_user_id = cancel.responsible
  }
  busy.value = true
  const r = await attempt(() => biz.post(`orders/${order.value.id}/cancel`, body))
  busy.value = false
  if (!r) return
  cancel.open = false
  cart.value = []
  const sm = r.summary || {}
  const parts = ['Orden anulada']
  if (sm.released) parts.push(`${sm.released} devuelto${sm.released > 1 ? 's' : ''} al inventario`)
  if (sm.merma) parts.push(`${sm.merma} en merma`)
  if (r.debt) {
    const who = members.value.find((m) => m.id === r.debt.user_id)?.name || r.debt.user_name || (r.debt.user_id === auth.user?.id ? auth.user?.name : null) || 'el responsable'
    parts.push(`se registró una deuda de ${biz.money(r.debt.amount)} a nombre de ${who}`)
    toast(parts.join(' · '), 'ok', 6000)
  } else toast(parts.join(' · '), 'ok', parts.length > 1 ? 5000 : undefined)
  if (biz.has('orders')) router.push({ name: 'orders' })
  else { order.value = null; cart.value = []; router.replace({ name: 'pos' }) }
}

function openPay() {
  pay.method = 'cash'
  pay.discount = order.value?.discount || 0
  pay.received = Math.ceil(amountDue.value * 100) / 100
  payOpen.value = true
  nextTick(() => receivedInput.value?.select())
}

async function confirmPay() {
  // paying closes the order: kitchen items that were never marchados would not reach the preparer
  const kitchenPending = biz.has('kitchen') && (
    cart.value.some((i) => i.product.send_to_kitchen)
    || (order.value?.items || []).some((i) => !i.fired_at && i.kitchen_status === 'draft'))
  if (kitchenPending && !confirm('Hay productos de cocina/barra sin marchar: no llegarán al elaborador al cobrar. ¿Cobrar de todos modos?')) return
  busy.value = true
  const dueAtPay = amountDue.value
  const payData = { payment_method: pay.method, amount_received: pay.method === 'cash' ? pay.received : null, discount: isAdmin.value ? (pay.discount || 0) : (order.value?.discount || 0), customer_id: customerId.value }
  let r
  if (order.value) {
    if (cart.value.length) {
      const o = await attempt(() => biz.post(`orders/${order.value.id}/items`, { items: itemsPayload() }))
      if (!o) { busy.value = false; return }
      order.value = o
      cart.value = []
    }
    r = await attempt(() => biz.post(`orders/${order.value.id}/pay`, payData))
  } else {
    if (type.value === 'table' && !tableId.value) { busy.value = false; return toast('Selecciona una mesa', 'error') }
    r = await attempt(() => biz.post('orders', { ...newOrderPayload(), pay: payData }))
  }
  busy.value = false
  if (!r) { if (order.value) await resyncOrder(); return }
  payOpen.value = false
  const change = pay.method === 'cash' ? pay.received - dueAtPay : 0
  toast(`Venta #${r.code} cobrada${change > 0 ? ` · Cambio ${biz.money(change)}` : ''}`, 'ok', 5000)
  cart.value = []
  const hadOrder = !!order.value
  order.value = null // closed: stop the customer watcher from editing a paid order
  customerId.value = null
  loadSaved()
  await refreshProducts()
  if (biz.has('customers')) customers.value = await biz.get('customers')
  if (hadOrder) router.push(biz.has('orders') ? { name: 'orders' } : { name: 'pos' })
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
.qty.locked { color: #64748b; }
.breakdown { margin: .3rem 0 0; padding-left: 1.1rem; }
.waive { display: flex; gap: .5rem; align-items: flex-start; margin-top: .8rem; }
.waive input { width: auto; margin-top: .15rem; }
.qty span { min-width: 1.6rem; text-align: center; font-variant-numeric: tabular-nums; }
.sep { padding: .4rem 0 .2rem; }
.totals { padding: .6rem 0; }
.total { font-size: 1.35rem; font-weight: 700; }
.actions { gap: .5rem; }
.warnbox { background: #fffbeb; border: 1px solid #fde68a; padding: .5rem; border-radius: 8px; margin-bottom: .5rem; }
.creditbox { background: #eff6ff; border: 1px solid #bfdbfe; padding: .4rem .5rem; border-radius: 8px; }
.warnbox.soft { background: #eff6ff; border-color: #bfdbfe; }
.paytotal { font-size: 2.2rem; font-weight: 800; text-align: center; margin-bottom: 1rem; }
.methods { display: grid; grid-template-columns: repeat(auto-fit, minmax(100px, 1fr)); gap: .4rem; }
.quick { margin-top: .6rem; }
.change { margin-top: .8rem; font-size: 1.2rem; text-align: center; }
@media (max-width: 1000px) { .pos { grid-template-columns: minmax(0, 1fr); height: auto; } .ticket { min-height: 420px; } }
</style>
