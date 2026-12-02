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
          <thead><tr><th>Cliente</th><th>Teléfono</th><th>Documento</th><th class="num">Límite</th><th class="num">Deuda</th><th></th></tr></thead>
          <tbody>
            <tr v-for="c in rows" :key="c.id">
              <td><a href="#" @click.prevent="openDetail(c)"><strong>{{ c.name }}</strong></a></td>
              <td>{{ c.phone || '—' }}</td>
              <td>{{ c.document || '—' }}</td>
              <td class="num muted">{{ c.credit_limit ? biz.money(c.credit_limit) : 'Sin límite' }}</td>
              <td class="num"><span :class="{ debt: c.balance > 0 }">{{ biz.money(c.balance) }}</span></td>
              <td class="num row" style="justify-content: flex-end">
                <button v-if="c.balance > 0" class="btn sm ok" @click="payment = { customer: c, amount: c.balance, method: 'cash', notes: '' }">Abonar</button>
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
        <label class="field">Límite de crédito (0 = sin límite)<input v-model.number="form.credit_limit" type="number" min="0" step="0.01" /></label>
      </form>
      <template #footer>
        <button v-if="form?.id" class="btn danger" @click="remove">Eliminar</button>
        <button class="btn" @click="form = null">Cancelar</button>
        <button class="btn primary" form="cform">Guardar</button>
      </template>
    </Modal>

    <Modal :open="!!payment" :title="`Abono de ${payment?.customer.name}`" @close="payment = null">
      <form v-if="payment" id="payform" class="form-grid" @submit.prevent="savePayment">
        <p class="muted" style="grid-column: 1 / -1">Deuda actual: <strong>{{ biz.money(payment.customer.balance) }}</strong></p>
        <label class="field">Monto<input v-model.number="payment.amount" type="number" min="0.01" step="0.01" :max="payment.customer.balance" required /></label>
        <label class="field">Método<select v-model="payment.method"><option value="cash">Efectivo</option><option value="card">Tarjeta</option><option value="transfer">Transferencia</option></select></label>
        <label class="field" style="grid-column: 1 / -1">Nota<input v-model="payment.notes" /></label>
      </form>
      <template #footer>
        <button class="btn" @click="payment = null">Cancelar</button>
        <button class="btn ok" form="payform">Registrar abono</button>
      </template>
    </Modal>

    <Modal :open="!!detail" :title="detail?.customer.name" width="720px" @close="detail = null">
      <div v-if="detail" class="grid grid-2">
        <div>
          <h3>Compras recientes</h3>
          <div class="table-wrap"><table class="table small"><tbody>
            <tr v-for="o in detail.orders" :key="o.id"><td>#{{ o.code }}</td><td>{{ new Date(o.paid_at).toLocaleDateString('es') }}</td><td><span class="badge">{{ PAY_METHODS[o.payment_method] }}</span></td><td class="num">{{ biz.money(o.total) }}</td></tr>
          </tbody></table></div>
          <div v-if="!detail.orders.length" class="empty small">Sin compras</div>
        </div>
        <div>
          <h3>Abonos</h3>
          <div class="table-wrap"><table class="table small"><tbody>
            <tr v-for="p in detail.payments" :key="p.id"><td>{{ new Date(p.created_at).toLocaleDateString('es') }}</td><td>{{ PAY_METHODS[p.method] }}</td><td class="num">{{ biz.money(p.amount) }}</td></tr>
          </tbody></table></div>
          <div v-if="!detail.payments.length" class="empty small">Sin abonos</div>
        </div>
      </div>
    </Modal>
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useBusiness } from '../stores/business'
import { attempt } from '../api'
import { PAY_METHODS } from '../modules'
import Modal from '../components/Modal.vue'
import StatTile from '../components/StatTile.vue'

const biz = useBusiness()
const list = ref([])
const search = ref('')
const withDebt = ref(false)
const form = ref(null)
const payment = ref(null)
const detail = ref(null)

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
  if (await attempt(() => biz.post(`customers/${p.customer.id}/payments`, { amount: p.amount, method: p.method, notes: p.notes }), 'Abono registrado')) { payment.value = null; load() }
}
async function openDetail(c) { detail.value = await biz.get(`customers/${c.id}`) }

onMounted(load)
</script>

<style scoped>
.debt { color: var(--danger); font-weight: 700; }
</style>
