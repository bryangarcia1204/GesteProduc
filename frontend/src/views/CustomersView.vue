<template>
  <div class="page">
    <div class="page-head">
      <h1>Clientes y crédito</h1>
      <span class="spacer" />
      <button class="btn primary" @click="edit()">＋ Nuevo cliente</button>
    </div>
    <div class="grid grid-tiles" style="margin-bottom: 1rem">
      <StatTile label="Clientes" :value="list.length" />
      <StatTile label="Con deuda" :value="list.filter((c) => c.balance > 0).length" />
      <StatTile label="Total por cobrar" :value="biz.money(list.reduce((a, c) => a + c.balance, 0))" />
    </div>
    <div class="card">
      <div class="row" style="margin-bottom: .8rem">
        <input v-model="search" placeholder="Buscar por nombre, teléfono o documento…" style="max-width: 340px" />
        <label class="check"><input v-model="withDebt" type="checkbox" /> Solo con deuda</label>
      </div>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Cliente</th><th>Teléfono</th><th>Documento</th><th class="num">Fondo</th><th class="num">Límite</th><th class="num">Disponible</th><th class="num">Deuda</th><th></th></tr></thead>
          <tbody>
            <tr v-for="c in rows" :key="c.id">
              <td><a href="#" @click.prevent="openDetail(c)"><strong>{{ c.name }}</strong></a></td>
              <td>{{ c.phone || '—' }}</td>
              <td>{{ c.document || '—' }}</td>
              <td class="num">{{ c.fund > 0 ? biz.money(c.fund) : '—' }}</td>
              <td class="num muted">{{ c.credit_limit ? biz.money(c.credit_limit) : 'Sin crédito' }}</td>
              <td class="num">
                <span v-if="!c.credit_limit" class="muted">Sin crédito</span>
                <span v-else-if="atLimit(c)" class="badge danger" title="El cliente alcanzó o superó su límite de crédito">Límite alcanzado</span>
                <span v-else>{{ biz.money(available(c)) }}</span>
              </td>
              <td class="num">
                <button v-if="c.balance > 0" class="debt-link" :class="{ over: atLimit(c) }" title="Ver detalle de la deuda" @click="openDetail(c)">{{ biz.money(c.balance) }}</button>
                <span v-else>{{ biz.money(c.balance) }}</span>
              </td>
              <td class="num row" style="justify-content: flex-end">
                <button v-if="c.balance > 0" class="btn sm ok" @click="startPayment(c)">Abonar</button>
                <button v-if="canFund" class="btn sm" @click="openFund(c)">Fondo</button>
                <button class="btn sm" @click="edit(c)">Editar</button>
              </td>
            </tr>
          </tbody>
        </table>
        <div v-if="!rows.length" class="empty">Sin clientes</div>
      </div>
    </div>

    <Modal :open="!!form" :title="form?.id ? 'Editar cliente' : 'Nuevo cliente'" @close="form = null">
      <form v-if="form" id="cform" class="form-grid" @submit.prevent="save">
        <label class="field">Nombre<input v-model="form.name" required /></label>
        <label class="field">Teléfono<input v-model="form.phone" /></label>
        <label class="field">Correo<input v-model="form.email" type="email" /></label>
        <label class="field">Documento<input v-model="form.document" /></label>
        <label class="field">Límite de crédito<input v-model.number="form.credit_limit" type="number" min="0" step="0.01" /><span class="muted small">0 = sin crédito (solo paga en el momento o con fondo). No puede ser menor que lo que el cliente debe hoy</span></label>
      </form>
      <template #footer>
        <button v-if="form?.id" class="btn danger" @click="remove">Eliminar</button>
        <button class="btn" @click="form = null">Cancelar</button>
        <button class="btn primary" form="cform">Guardar</button>
      </template>
    </Modal>

    <Modal :open="!!payment" :title="`Abono de ${payment?.customer.name}`" @close="payment = null">
      <form v-if="payment" id="payform" class="form-grid" @submit.prevent="savePayment">
        <p class="muted" style="grid-column: 1 / -1; margin: 0">Deuda actual: <strong>{{ biz.money(payment.customer.balance) }}</strong></p>
        <div v-if="payment.orders.length" class="pay-orders" style="grid-column: 1 / -1">
          <div class="small"><strong>¿Qué pedido paga?</strong> <span class="muted">Si no eliges ninguno, el abono se aplica a los pedidos más antiguos primero.</span></div>
          <label v-for="o in payment.orders" :key="o.order_id" class="check pay-order">
            <input v-model="payment.selected" type="checkbox" :value="o.order_id" @change="syncPaymentAmount" />
            <span>#{{ o.code }}</span>
            <span class="muted small">{{ fmtDate(o.created_at) }} · {{ o.kind === 'open' ? 'por cobrar' : 'a crédito' }}</span>
            <span class="spacer" />
            <span class="small">Resta <strong>{{ biz.money(o.remaining) }}</strong></span>
          </label>
        </div>
        <label class="field">Monto<input v-model.number="payment.amount" type="number" min="0.01" step="0.01" :max="payment.customer.balance" required /></label>
        <label class="field">Método<select v-model="payment.method"><option value="cash">Efectivo</option><option value="card">Tarjeta</option><option value="transfer">Transferencia</option></select></label>
        <label class="field" style="grid-column: 1 / -1">Nota<input v-model="payment.notes" /></label>
      </form>
      <template #footer>
        <button class="btn" @click="payment = null">Cancelar</button>
        <button class="btn ok" form="payform">Registrar abono</button>
      </template>
    </Modal>

    <Modal :open="!!fundForm" :title="`Fondo de ${fundForm?.customer.name}`" width="640px" @close="fundForm = null">
      <div v-if="fundForm">
        <p style="margin-top: 0">Fondo actual: <strong>{{ biz.money(fundForm.customer.fund || 0) }}</strong></p>
        <form id="fundform" class="form-grid" @submit.prevent="saveFund">
          <div class="tabs" style="grid-column: 1 / -1">
            <button type="button" class="tab" :class="{ active: fundForm.type === 'deposit' }" @click="fundForm.type = 'deposit'">Agregar fondo</button>
            <button type="button" class="tab" :class="{ active: fundForm.type === 'withdraw' }" @click="fundForm.type = 'withdraw'">Devolver fondo</button>
          </div>
          <label class="field">Monto<input v-model.number="fundForm.amount" type="number" min="0.01" step="0.01" :max="fundForm.type === 'withdraw' ? fundForm.customer.fund : undefined" required /></label>
          <label class="field">Método de pago<select v-model="fundForm.method"><option value="cash">Efectivo</option><option value="card">Tarjeta</option><option value="transfer">Transferencia</option></select></label>
          <label class="field" style="grid-column: 1 / -1">{{ fundForm.method === 'cash' ? 'Notas' : 'Referencia del pago (obligatoria)' }}<input v-model="fundForm.notes" :required="fundForm.method !== 'cash'" maxlength="190" /></label>
          <p class="muted small" style="grid-column: 1 / -1; margin: 0">El efectivo requiere la caja abierta y {{ fundForm.type === 'deposit' ? 'entra a' : 'sale de' }} la caja. Tarjeta y transferencia no mueven la caja.</p>
        </form>
        <h3>Historial del fondo</h3>
        <div class="table-wrap"><table class="table small">
          <thead><tr><th>Tipo</th><th>Fecha</th><th class="num">Monto</th><th>Método</th><th>Notas</th></tr></thead>
          <tbody>
            <tr v-for="m in fundForm.movements" :key="m.id || m.created_at">
              <td>{{ FUND_TYPES[m.type] || m.type }}<span v-if="m.order_id" class="muted"> #{{ m.order_id }}</span></td>
              <td>{{ fmtDate(m.created_at) }}</td>
              <td class="num">{{ m.type === 'deposit' || m.type === 'release' ? '+' : '−' }}{{ biz.money(m.amount) }}</td>
              <td>{{ m.method ? PM[m.method] || m.method : '—' }}</td>
              <td>{{ m.notes || '—' }}</td>
            </tr>
          </tbody>
        </table></div>
        <div v-if="!fundForm.movements.length" class="empty small">Sin movimientos</div>
      </div>
      <template #footer>
        <button class="btn" @click="fundForm = null">Cerrar</button>
        <button class="btn primary" form="fundform">{{ fundForm?.type === 'withdraw' ? 'Devolver fondo' : 'Agregar fondo' }}</button>
      </template>
    </Modal>

    <Modal :open="!!detail" :title="`Deuda de ${detail?.customer.name}`" width="760px" @close="detail = null">
      <div v-if="detail" class="debt-modal">
        <div class="debt-total" :class="{ over: atLimit(detail.customer) }">
          <div class="big">{{ detail.customer.balance > 0 ? `Debe ${biz.money(detail.customer.balance)}` : 'Sin deuda' }}</div>
          <div v-if="detail.customer.fund > 0" class="fund-line">Saldo a favor: <strong>{{ biz.money(detail.customer.fund) }}</strong></div>
          <div class="muted small">
            <template v-if="detail.customer.credit_limit">Límite {{ biz.money(detail.customer.credit_limit) }} · Disponible {{ biz.money(Math.max(0, available(detail.customer))) }}</template>
            <template v-else>Sin crédito</template>
          </div>
          <div v-if="atLimit(detail.customer)" class="badge danger" style="margin-top: .3rem">Alcanzó o superó su límite de crédito</div>
        </div>

        <h3>Pedidos por cobrar</h3>
        <div v-for="o in detail.open_orders || []" :key="o.id" class="card order-card">
          <div class="row" style="margin-bottom: .4rem">
            <strong>#{{ o.code }}</strong>
            <span class="muted small">{{ fmtDate(o.created_at || o.marched_at || o.updated_at) }}</span>
            <span v-if="o.debt" class="badge" :class="DEBT_STATE[o.debt.state]?.tone">{{ DEBT_STATE[o.debt.state]?.label }}</span>
            <span class="spacer" />
            <strong>{{ biz.money(o.credit_amount ?? o.total) }}</strong>
            <button v-if="o.debt?.remaining > 0" class="btn sm ok" @click="startPayment(detail.customer, [o.id])">Abonar</button>
            <button v-if="canCharge" class="btn sm primary" @click="charge(o)">Cobrar</button>
          </div>
          <div v-if="o.fund_used > 0" class="muted small" style="margin-bottom: .4rem">
            Ya pagado (saldo a favor y abonos): {{ biz.money(o.fund_used) }}<template v-if="o.debt?.paid > 0"> · abonos: {{ biz.money(o.debt.paid) }}</template> · Deuda: {{ biz.money(o.credit_amount ?? 0) }}
          </div>
          <div class="table-wrap"><table class="table small">
            <thead><tr><th>Producto</th><th class="num">Valor</th><th class="num">Total</th></tr></thead>
            <tbody><tr v-for="(i, k) in o.items || []" :key="k"><td>{{ i.name }} × {{ i.quantity }}</td><td class="num">{{ biz.money(i.price) }}</td><td class="num">{{ biz.money(i.total) }}</td></tr></tbody>
          </table></div>
        </div>
        <div v-if="!(detail.open_orders || []).length" class="empty small">
          <template v-if="detail.customer.balance > 0">Esta deuda viene de compras a crédito anteriores (ver abajo). Puedes registrar un abono.</template>
          <template v-else>No hay pedidos por cobrar</template>
        </div>
        <div v-if="detail.customer.balance > 0 || canFund" class="row" style="margin-top: .6rem">
          <button v-if="detail.customer.balance > 0" class="btn sm ok" @click="startPayment(detail.customer)">Registrar abono</button>
          <button v-if="canFund" class="btn sm" @click="openFund(detail.customer)">Fondo</button>
        </div>

        <h3>Compras a crédito recientes</h3>
        <details v-for="o in detail.credit_orders || []" :key="o.id" class="credit-order">
          <summary>
            <strong>#{{ o.code }}</strong>
            <span class="muted small">{{ fmtDate(o.paid_at) }}</span>
            <span v-if="o.debt" class="badge" :class="DEBT_STATE[o.debt.state]?.tone">{{ DEBT_STATE[o.debt.state]?.label }}</span>
            <span class="spacer" />
            <span v-if="o.debt && o.debt.state !== 'paid'" class="small">Resta <strong>{{ biz.money(o.debt.remaining) }}</strong> de</span>
            <strong>{{ biz.money(o.total) }}</strong>
            <button v-if="o.debt?.remaining > 0" type="button" class="btn sm ok" @click.prevent="startPayment(detail.customer, [o.id])">Abonar</button>
            <button v-if="isAdmin" type="button" class="btn sm ghost" title="Historial de la orden (ediciones, cocina, cobro)" @click.prevent="historyOf = o.id">🕘</button>
          </summary>
          <div v-if="o.debt" class="muted small" style="margin: .3rem 0">
            Deuda {{ biz.money(o.debt.original) }} · Abonado {{ biz.money(o.debt.paid) }} · Resta {{ biz.money(o.debt.remaining) }}<template v-if="o.fund_used > 0"> · Pagado con saldo a favor: {{ biz.money(Math.max(0, o.total - o.debt.original)) }}</template>
          </div>
          <div class="table-wrap"><table class="table small">
            <tbody><tr v-for="(i, k) in o.items || []" :key="k"><td>{{ i.name }} × {{ i.quantity }}</td><td class="num">{{ biz.money(i.price) }}</td><td class="num">{{ biz.money(i.total) }}</td></tr></tbody>
          </table></div>
        </details>
        <div v-if="!(detail.credit_orders || []).length" class="empty small">Sin compras a crédito</div>

        <div class="grid grid-2" style="margin-top: 1rem">
          <div>
            <h3>Compras recientes</h3>
            <div class="table-wrap"><table class="table small"><tbody>
              <tr v-for="o in detail.orders" :key="o.id">
                <td><button v-if="isAdmin" class="btn sm ghost" title="Historial de la orden (ediciones, cocina, cobro)" @click="historyOf = o.id">🕘 #{{ o.code }}</button><template v-else>#{{ o.code }}</template></td>
                <td>{{ fmtDate(o.paid_at) }}</td><td><span class="badge">{{ PM[o.payment_method] }}</span></td><td class="num">{{ biz.money(o.total) }}</td>
              </tr>
            </tbody></table></div>
            <div v-if="!detail.orders.length" class="empty small">Sin compras</div>
          </div>
          <div>
            <h3>Abonos</h3>
            <div class="table-wrap"><table class="table small"><tbody>
              <tr v-for="p in detail.payments" :key="p.id">
                <td>{{ fmtDate(p.created_at) }}</td><td>{{ PM[p.method] }}</td>
                <td class="small muted">{{ (p.applied_to || []).length ? (p.applied_to || []).map((a) => `#${a.code ?? a.order_id}`).join(', ') : '—' }}</td>
                <td class="num">{{ biz.money(p.amount) }}</td>
              </tr>
            </tbody></table></div>
            <div v-if="!detail.payments.length" class="empty small">Sin abonos</div>
          </div>
        </div>
      </div>
    </Modal>
    <OrderHistory v-if="isAdmin" :open="!!historyOf" :order-id="historyOf" @close="historyOf = null" />
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useBusiness } from '../stores/business'
import { attempt } from '../api'
import { PAY_METHODS } from '../modules'
import Modal from '../components/Modal.vue'
import StatTile from '../components/StatTile.vue'
import OrderHistory from '../components/OrderHistory.vue'

const biz = useBusiness()
const router = useRouter()
const route = useRoute()
const canCharge = biz.can('owner', 'admin', 'cajero')
const canFund = biz.can('owner', 'admin')
const isAdmin = canFund // owner / admin: history of an order
const historyOf = ref(null)
const PM = { ...PAY_METHODS, fund: 'Saldo a favor' }
const DEBT_STATE = { pending: { label: 'Pendiente', tone: 'warn' }, partial: { label: 'Abono parcial', tone: 'info' }, paid: { label: 'Pagado', tone: 'ok' } }
const FUND_TYPES = { deposit: 'Depósito', withdraw: 'Retiro', use: 'Uso en orden', release: 'Devuelto por anulación' }
const list = ref([])
const search = ref('')
const withDebt = ref(false)
const form = ref(null)
const payment = ref(null)
const detail = ref(null)
const fundForm = ref(null)

const rows = computed(() => {
  const s = search.value.toLowerCase()
  return list.value.filter((c) => (!withDebt.value || c.balance > 0) && (!s || [c.name, c.phone, c.document].some((v) => (v || '').toLowerCase().includes(s))))
})
const load = async () => { list.value = await biz.get('customers') }
const edit = (c) => { form.value = c ? { ...c } : { name: '', phone: '', email: '', document: '', credit_limit: 0 } }

async function save() {
  const f = { ...form.value, email: form.value.email || null }
  if (await attempt(() => (f.id ? biz.put(`customers/${f.id}`, f) : biz.post('customers', f)), 'Cliente guardado')) { form.value = null; load() }
}
async function remove() {
  if (confirm('¿Eliminar cliente?') && (await attempt(() => biz.del(`customers/${form.value.id}`), 'Eliminado'))) { form.value = null; load() }
}
async function savePayment() {
  const p = payment.value
  const body = { amount: p.amount, method: p.method, notes: p.notes, order_ids: p.selected.length ? p.selected : undefined }
  if (await attempt(() => biz.post(`customers/${p.customer.id}/payments`, body), 'Abono registrado')) { payment.value = null; load() }
}
async function openDetail(c) { detail.value = await biz.get(`customers/${c.id}`) }
const available = (c) => (c.credit_limit ? c.credit_limit - c.balance : null)
const atLimit = (c) => c.credit_limit > 0 && c.balance >= c.credit_limit
const fmtDate = (d) => (d ? new Date(d).toLocaleDateString('es') : '—')
async function openFund(c) {
  const d = await biz.get(`customers/${c.id}`)
  detail.value = null
  fundForm.value = { customer: d.customer, movements: d.fund_movements || [], type: 'deposit', amount: null, method: 'cash', notes: '' }
}
async function saveFund() {
  const f = fundForm.value
  const body = { type: f.type, amount: f.amount, method: f.method, notes: f.notes || null }
  if (await attempt(() => biz.post(`customers/${f.customer.id}/fund`, body), f.type === 'deposit' ? 'Fondo agregado' : 'Fondo devuelto')) {
    const d = await biz.get(`customers/${f.customer.id}`)
    fundForm.value = { ...f, customer: d.customer, movements: d.fund_movements || [], amount: null, notes: '' }
    load()
  }
}
// the abono can target specific credit orders; without a choice it pays the oldest first
async function startPayment(c, selected = []) {
  const d = await attempt(() => biz.get(`customers/${c.id}`))
  if (!d) return
  detail.value = null
  payment.value = { customer: d.customer, amount: d.customer.balance, method: 'cash', notes: '', orders: d.debt_orders || [], selected: [...selected] }
  syncPaymentAmount()
}
function syncPaymentAmount() {
  const p = payment.value
  if (!p) return
  const chosen = p.orders.filter((o) => p.selected.includes(o.order_id))
  const sum = chosen.reduce((a, o) => a + Number(o.remaining || 0), 0)
  p.amount = Math.round(Math.min(p.customer.balance, chosen.length ? sum : p.customer.balance) * 100) / 100
}
function charge(o) { router.push({ name: 'pos', params: { slug: route.params.slug }, query: { order: o.id, pay: '1' } }) }

onMounted(load)
</script>

<style scoped>
.debt-link { background: none; border: 0; padding: 0; font: inherit; font-weight: 700; color: var(--danger); text-decoration: underline; cursor: pointer; }
.debt-link.over { background: #fee2e2; padding: .1rem .4rem; border-radius: 6px; }
.debt-total { padding: .8rem 1rem; border-radius: 10px; background: #f1f5f9; margin-bottom: .6rem; }
.debt-total.over { background: #fee2e2; }
.fund-line { color: var(--ok, #15803d); margin-bottom: .2rem; }
.debt-total .big { font-size: 1.6rem; font-weight: 800; color: var(--danger); }
.order-card { margin-bottom: .6rem; padding: .7rem; }
.order-card .row { flex-wrap: wrap; }
.credit-order { border: 1px solid #e2e8f0; border-radius: 8px; padding: .4rem .7rem; margin-bottom: .4rem; }
.credit-order summary { display: flex; gap: .6rem; align-items: center; cursor: pointer; flex-wrap: wrap; }
.pay-orders { display: grid; gap: .3rem; max-height: 14rem; overflow-y: auto; }
.pay-order { display: flex; gap: .5rem; align-items: center; flex-wrap: wrap; padding: .3rem .5rem; border: 1px solid #e2e8f0; border-radius: 8px; }
</style>
