<template>
  <div class="page">
    <div class="page-head">
      <h1>Deudas del personal</h1>
      <span class="spacer" />
      <div class="tabs">
        <button class="tab" :class="{ active: status === 'open' }" @click="status = 'open'">Pendientes</button>
        <button class="tab" :class="{ active: status === 'all' }" @click="status = 'all'">Todas</button>
      </div>
    </div>

    <div v-if="!isAdmin" class="card info-banner">
      <strong>¿Cómo se salda una deuda?</strong>
      La deuda solo desaparece cuando se paga en dinero o cuando el dueño/administrador valida que el producto fue devuelto físicamente.
      Si recuperaste el producto, puedes reportarlo desde el detalle; un administrador deberá validarlo.
    </div>

    <div v-if="isAdmin" class="grid grid-2 top">
      <StatTile label="Total adeudado por el personal" :value="biz.money(summary.total)" :tone="summary.total > 0 ? 'warn' : null" :hint="summary.by_user.length ? `${summary.by_user.length} trabajador(es) con deuda` : 'Nadie debe nada'" />
      <div class="card">
        <div class="row">
          <h2 style="margin: 0">Por trabajador</h2>
          <span class="spacer" />
          <button v-if="userFilter" class="btn sm ghost" @click="userFilter = null">Quitar filtro</button>
        </div>
        <div v-if="!summary.by_user.length" class="empty small">Sin deudas pendientes</div>
        <div class="workers">
          <button v-for="w in summary.by_user" :key="w.user_id" class="worker" :class="{ active: userFilter === w.user_id }" @click="userFilter = userFilter === w.user_id ? null : w.user_id">
            <span class="wname">{{ w.name }}</span>
            <span class="muted small">{{ w.count }} deuda(s)</span>
            <strong class="num">{{ biz.money(w.balance) }}</strong>
          </button>
        </div>
      </div>
    </div>

    <div class="card" style="margin-top: 1rem">
      <div v-if="!loaded" class="empty">Cargando…</div>
      <div v-else-if="!debts.length" class="empty">Sin deudas 🎉</div>
      <div v-else class="table-wrap">
        <table class="table">
          <thead>
            <tr>
              <th v-if="isAdmin">Trabajador</th><th>Concepto</th><th>Tipo</th>
              <th class="num">Monto</th><th class="num">Pagado</th><th class="num">Saldo</th>
              <th>Estado</th><th>Fecha</th><th />
            </tr>
          </thead>
          <tbody>
            <tr v-for="d in debts" :key="d.id">
              <td v-if="isAdmin">{{ d.user_name }}</td>
              <td>{{ d.concept }}</td>
              <td><span class="badge">{{ KINDS[d.kind] || d.kind }}</span></td>
              <td class="num">{{ biz.money(d.amount) }}</td>
              <td class="num">{{ biz.money(d.paid_amount) }}</td>
              <td class="num"><strong>{{ biz.money(d.balance) }}</strong></td>
              <td><span class="badge" :class="STATUS[d.status]?.tone">{{ STATUS[d.status]?.label || d.status }}</span></td>
              <td class="small">{{ fmt(d.created_at) }}</td>
              <td><button class="btn sm" @click="openDetail(d)">Ver</button></td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>

    <Modal :open="!!sel" :title="sel ? `Deuda #${sel.id}` : ''" width="640px" @close="sel = null">
      <div v-if="sel" class="detail">
        <div class="row" style="flex-wrap: wrap">
          <span class="badge">{{ KINDS[sel.kind] || sel.kind }}</span>
          <span class="badge" :class="STATUS[sel.status]?.tone">{{ STATUS[sel.status]?.label || sel.status }}</span>
          <span class="muted small">{{ fmt(sel.created_at) }}</span>
        </div>
        <p style="margin: .6rem 0 0"><strong>{{ sel.concept }}</strong><span v-if="isAdmin" class="muted"> · {{ sel.user_name }}</span></p>
        <div class="grid grid-tiles" style="margin-top: .8rem">
          <StatTile label="Monto" :value="biz.money(sel.amount)" />
          <StatTile label="Pagado" :value="biz.money(sel.paid_amount)" />
          <StatTile label="Saldo" :value="biz.money(sel.balance)" :tone="sel.balance > 0 ? 'danger' : null" />
        </div>

        <p v-if="sel.details?.reason" class="small"><strong>Motivo:</strong> {{ sel.details.reason }}</p>
        <p v-if="sel.details?.expected !== undefined && sel.details?.expected !== null" class="small">
          <strong>{{ sel.kind === 'cash_shortage' ? 'Esperado' : 'Sistema' }}:</strong> {{ fmtQty(sel.details.expected, sel.kind) }}
          · <strong>Contado:</strong> {{ fmtQty(sel.details.counted, sel.kind) }}
        </p>

        <div v-if="sel.details?.items?.length" class="table-wrap">
          <table class="table small">
            <thead><tr><th>Producto</th><th class="num">Precio</th><th class="num">Total</th></tr></thead>
            <tbody>
              <tr v-for="(it, i) in sel.details.items" :key="i">
                <td>{{ it.name }} × {{ +it.quantity }}</td>
                <td class="num">{{ biz.money(it.price) }}</td>
                <td class="num">{{ biz.money(it.total) }}</td>
              </tr>
            </tbody>
          </table>
        </div>

        <div v-if="sel.recovery_note" class="note">
          <strong>Recuperación reportada<span v-if="sel.recovery_reported_at"> ({{ fmt(sel.recovery_reported_at) }})</span>:</strong> {{ sel.recovery_note }}
        </div>
        <div v-if="sel.resolution_note || sel.resolved_at" class="note">
          <strong>Resolución<span v-if="sel.resolved_at"> ({{ fmt(sel.resolved_at) }})</span>:</strong> {{ sel.resolution_note || '—' }}
        </div>

        <template v-if="sel.payments?.length">
          <h3>Pagos</h3>
          <div class="table-wrap">
            <table class="table small">
              <tbody>
                <tr v-for="(p, i) in sel.payments" :key="i">
                  <td>{{ fmt(p.created_at) }}</td><td>{{ PAY_METHODS[p.method] || p.method }}</td>
                  <td class="num">{{ biz.money(p.amount) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </template>

        <!-- worker: report recovery -->
        <form v-if="canReport" class="action" @submit.prevent="report">
          <h3>Reportar recuperación del producto</h3>
          <p class="muted small">Indica cómo se recuperó el producto. El dueño/administrador debe validarlo para que la deuda se cancele.</p>
          <label class="field">Nota (obligatoria)<textarea v-model="reportNote" rows="2" required /></label>
          <button class="btn" :disabled="busy">Reportar recuperación</button>
        </form>

        <p v-if="sel.status === 'recovery_reported' && !isAdmin" class="muted small">Recuperación reportada: esperando validación del dueño/administrador.</p>

        <!-- admin actions -->
        <template v-if="canSettle">
          <form v-if="isOpenDebt" class="action" @submit.prevent="pay">
            <h3>Registrar pago</h3>
            <div class="form-grid">
              <label class="field">Monto<input v-model.number="payForm.amount" type="number" min="0.01" step="0.01" :max="sel.balance" required /></label>
              <label class="field">Método
                <select v-model="payForm.method"><option v-for="(l, k) in METHODS" :key="k" :value="k">{{ l }}</option></select>
              </label>
            </div>
            <label class="field">{{ payForm.method === 'cash' ? 'Notas' : 'Referencia del pago (obligatoria)' }}<input v-model="payForm.notes" :required="payForm.method !== 'cash'" placeholder="Nº de operación o comprobante" /></label>
            <p v-if="payForm.method === 'cash'" class="muted small">El pago en efectivo requiere una caja abierta y entra a la caja como entrada de efectivo.</p>
            <button class="btn primary" :disabled="busy">Registrar pago</button>
          </form>

          <form v-if="canValidate" class="action" @submit.prevent="validate">
            <h3>Validar recuperación del producto</h3>
            <p class="muted small">Confirma que el producto fue devuelto físicamente: volverá al inventario y la deuda quedará cancelada.</p>
            <label class="field">Nota (opcional)<input v-model="validateNote" /></label>
            <button class="btn ok" :disabled="busy">Validar y devolver al inventario</button>
          </form>

          <form v-if="sel.status === 'recovery_reported'" class="action" @submit.prevent="reject">
            <h3>Rechazar recuperación</h3>
            <label class="field">Motivo del rechazo (obligatorio)<input v-model="rejectNote" required /></label>
            <button class="btn danger" :disabled="busy">Rechazar recuperación</button>
          </form>
        </template>
        <p v-else-if="isAdmin && isOpenDebt" class="muted small">No puedes saldar tu propia deuda; solo el dueño puede hacerlo.</p>
      </div>
    </Modal>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useBusiness } from '../stores/business'
import { useAuth } from '../stores/auth'
import { attempt } from '../api'
import { PAY_METHODS } from '../modules'
import Modal from '../components/Modal.vue'
import StatTile from '../components/StatTile.vue'

const biz = useBusiness()
const auth = useAuth()

const KINDS = { cancelled_order: 'Orden anulada', cash_shortage: 'Faltante de caja', stock_shortage: 'Faltante de inventario' }
const STATUS = {
  open: { label: 'Pendiente', tone: 'warn' },
  recovery_reported: { label: 'Recuperación reportada', tone: 'info' },
  paid: { label: 'Pagada', tone: 'ok' },
  returned: { label: 'Producto devuelto', tone: 'ok' },
}
const METHODS = { cash: PAY_METHODS.cash, card: PAY_METHODS.card, transfer: PAY_METHODS.transfer }

const isAdmin = computed(() => biz.can('owner', 'admin'))
const status = ref('open')
const userFilter = ref(null)
const debts = ref([])
const loaded = ref(false)
const summary = reactive({ total: 0, by_user: [] })
const sel = ref(null)
const busy = ref(false)
const payForm = reactive({ amount: 0, method: 'cash', notes: '' })
const reportNote = ref('')
const validateNote = ref('')
const rejectNote = ref('')

const isOpenDebt = computed(() => sel.value && ['open', 'recovery_reported'].includes(sel.value.status))
const isOwnDebt = computed(() => sel.value && sel.value.user_id === auth.user?.id)
// the server forbids settling your own debt unless you are the owner
const canSettle = computed(() => isAdmin.value && !(isOwnDebt.value && biz.role !== 'owner'))
const canValidate = computed(() => isOpenDebt.value && sel.value.kind !== 'cash_shortage')
const canReport = computed(() => sel.value && sel.value.status === 'open' && sel.value.kind !== 'cash_shortage' && (isOwnDebt.value || isAdmin.value))

const fmt = (d) => (d ? new Date(d).toLocaleString('es', { dateStyle: 'short', timeStyle: 'short' }) : '—')
const fmtQty = (v, kind) => (kind === 'cash_shortage' ? biz.money(v) : `${+v} u.`)

async function load() {
  const params = { status: status.value }
  if (isAdmin.value && userFilter.value) params.user_id = userFilter.value
  const r = await attempt(() => biz.get('debts', params))
  if (r) debts.value = r
  loaded.value = true
  if (isAdmin.value) {
    const s = await attempt(() => biz.get('debts/summary'))
    if (s) { summary.total = s.total; summary.by_user = s.by_user || [] }
  }
  // keep the open modal in sync with fresh data
  if (sel.value) {
    const fresh = debts.value.find((x) => x.id === sel.value.id)
    if (fresh) sel.value = fresh
    else sel.value = null
  }
}

function openDetail(d) {
  sel.value = d
  payForm.amount = +d.balance
  payForm.method = 'cash'
  payForm.notes = ''
  reportNote.value = ''
  validateNote.value = ''
  rejectNote.value = ''
}

async function run(fn, ok) {
  busy.value = true
  const r = await attempt(fn, ok)
  busy.value = false
  if (r === undefined) return
  await load()
  if (sel.value) { payForm.amount = +sel.value.balance; payForm.notes = '' } // the modal stays open after a partial payment
}

const pay = () => run(() => biz.post(`debts/${sel.value.id}/payments`, { amount: payForm.amount, method: payForm.method, notes: payForm.notes || undefined }), 'Pago registrado')
const report = () => run(() => biz.post(`debts/${sel.value.id}/report-recovery`, { note: reportNote.value }), 'Recuperación reportada')
const validate = () => {
  if (!confirm('¿Confirmas que el producto fue devuelto físicamente? Volverá al inventario y la deuda se cancelará.')) return
  return run(() => biz.post(`debts/${sel.value.id}/validate-recovery`, { note: validateNote.value || undefined }), 'Recuperación validada')
}
const reject = () => run(() => biz.post(`debts/${sel.value.id}/reject-recovery`, { note: rejectNote.value }), 'Recuperación rechazada')

watch([status, userFilter], load)
onMounted(load)
</script>

<style scoped>
.info-banner { background: #eff6ff; border-color: #bfdbfe; margin-bottom: 1rem; line-height: 1.45; }
.top { align-items: start; }
.workers { display: grid; gap: .4rem; margin-top: .6rem; }
.worker { display: flex; gap: .6rem; align-items: center; flex-wrap: wrap; text-align: left; padding: .5rem .7rem; border: 1px solid var(--border, #e2e8f0); border-radius: 8px; background: #fff; cursor: pointer; font: inherit; min-width: 0; }
.worker:hover, .worker.active { background: #fef3c7; border-color: #fcd34d; }
.worker .wname { flex: 1; min-width: 0; overflow-wrap: anywhere; font-weight: 600; }
.detail { min-width: 0; }
.detail h3 { margin: 1rem 0 .4rem; font-size: 1rem; }
.note { margin-top: .6rem; padding: .5rem .7rem; background: #f8fafc; border-radius: 8px; font-size: .9rem; overflow-wrap: anywhere; }
.action { margin-top: 1rem; padding-top: .8rem; border-top: 1px solid #e2e8f0; display: grid; gap: .6rem; }
.action h3 { margin: 0; }
.action p { margin: 0; }
</style>
