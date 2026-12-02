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

    <!-- shift close cases: admin reviews, workers see their own -->
    <section v-if="findings.length" class="findings">
      <h2>{{ isAdmin ? 'Cierres de turno por revisar' : 'Tus casos de cierre' }}</h2>
      <div v-for="f in findings" :key="f.id" class="card finding">
        <div class="row" style="flex-wrap: wrap">
          <strong v-if="isAdmin">{{ f.user_name }}</strong>
          <span class="badge">Orden {{ f.details?.code || `#${f.order_id}` }}</span>
          <span class="badge" :class="FINDING_STATUS[f.status]?.tone">{{ FINDING_STATUS[f.status]?.label || f.status }}</span>
          <span class="spacer" />
          <strong class="num">{{ biz.money(f.amount) }}</strong>
        </div>
        <p class="small expl"><strong>Explicación del trabajador:</strong> {{ f.explanation || '—' }}</p>
        <div v-if="f.details?.items?.length" class="table-wrap">
          <table class="table small">
            <thead><tr><th>Producto</th><th class="num">Precio</th><th class="num">Total</th></tr></thead>
            <tbody>
              <tr v-for="(it, i) in f.details.items" :key="i">
                <td>{{ it.name }} × {{ +it.quantity }}</td>
                <td class="num">{{ biz.money(it.price) }}</td>
                <td class="num">{{ biz.money(it.total) }}</td>
              </tr>
            </tbody>
          </table>
        </div>
        <div v-if="f.status !== 'pending'" class="note">
          <strong>Decisión<span v-if="f.decided_at"> ({{ fmt(f.decided_at) }})</span>:</strong> {{ f.decision_note || 'Sin nota' }}
        </div>
        <template v-if="isAdmin && f.status === 'pending'">
          <p v-if="isOwnFinding(f)" class="muted small">Es tu propio caso: solo el dueño puede decidirlo.</p>
          <div v-else class="row" style="flex-wrap: wrap">
            <button class="btn danger" @click="openDecide(f, true)">Aplicar deuda</button>
            <button class="btn" @click="openDecide(f, false)">Descartar</button>
          </div>
        </template>
        <p v-else-if="!isAdmin && f.status === 'pending'" class="muted small">Un administrador revisará tu explicación.</p>
      </div>
    </section>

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
              <td>
                <span class="badge" :class="STATUS[d.status]?.tone">{{ STATUS[d.status]?.label || d.status }}</span>
                <span v-if="isOverdue(d)" class="badge danger" style="margin-left: .3rem">Vencida</span>
                <div v-if="d.due_at && isOpenStatus(d)" class="small" :class="isOverdue(d) ? 'overdue' : 'muted'">Vence {{ fmt(d.due_at) }}</div>
              </td>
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
          <span v-if="isOverdue(sel)" class="badge danger">Vencida</span>
          <span class="muted small">{{ fmt(sel.created_at) }}</span>
        </div>
        <div v-if="sel.due_at && isOpenStatus(sel)" class="note" :class="{ 'note-danger': isOverdue(sel) }">
          <strong>{{ isOverdue(sel) ? 'Plazo vencido el' : 'Vence' }} {{ fmt(sel.due_at) }}.</strong>
          <template v-if="sel.kind === 'stock_shortage'"> Plazo para devolver el producto. Si no se devuelve el producto a tiempo, el responsable debe pagarlo en dinero.</template>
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

        <p v-if="isMoneyOnly(sel) && isOpenDebt" class="muted small note">
          {{ sel.kind === 'cash_shortage' ? 'Un faltante de caja' : 'Una orden sin marchar' }} solo se salda pagando en dinero; no admite recuperación de producto.
        </p>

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

    <Modal :open="!!decide.f" :title="decide.apply ? 'Aplicar deuda' : 'Descartar caso'" width="460px" @close="decide.f = null">
      <form v-if="decide.f" class="action" style="border: 0; margin: 0; padding: 0" @submit.prevent="sendDecision">
        <p class="small">
          Orden <strong>{{ decide.f.details?.code || `#${decide.f.order_id}` }}</strong> de {{ decide.f.user_name }} por <strong>{{ biz.money(decide.f.amount) }}</strong>.
          {{ decide.apply ? 'Se registrará como deuda del trabajador.' : 'No se generará ninguna deuda.' }}
        </p>
        <label class="field">Nota (opcional)<input v-model="decide.note" /></label>
        <div class="row">
          <span class="spacer" />
          <button type="button" class="btn" @click="decide.f = null">Cancelar</button>
          <button class="btn" :class="decide.apply ? 'danger' : 'primary'" :disabled="busy">{{ decide.apply ? 'Aplicar deuda' : 'Descartar' }}</button>
        </div>
      </form>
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

const KINDS = { cancelled_order: 'Orden anulada', cash_shortage: 'Faltante de caja', stock_shortage: 'Faltante de inventario', unfired_order: 'Orden sin marchar' }
const FINDING_STATUS = {
  pending: { label: 'Pendiente de revisión', tone: 'warn' },
  debt_applied: { label: 'Deuda aplicada', tone: 'danger' },
  dismissed: { label: 'Descartada', tone: 'ok' },
}
// kinds settled only with money (no product recovery)
const MONEY_ONLY = ['cash_shortage', 'unfired_order']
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
const findings = ref([])
const decide = reactive({ f: null, apply: false, note: '' })

const isOpenDebt = computed(() => sel.value && ['open', 'recovery_reported'].includes(sel.value.status))
const isOwnDebt = computed(() => sel.value && sel.value.user_id === auth.user?.id)
// the server forbids settling your own debt unless you are the owner
const canSettle = computed(() => isAdmin.value && !(isOwnDebt.value && biz.role !== 'owner'))
const isMoneyOnly = (d) => MONEY_ONLY.includes(d.kind)
const isOpenStatus = (d) => ['open', 'recovery_reported'].includes(d.status)
const isOverdue = (d) => !!d.overdue && isOpenStatus(d)
const isOwnFinding = (f) => auth.user?.id === f.user_id && biz.role !== 'owner'
const canValidate = computed(() => isOpenDebt.value && !isMoneyOnly(sel.value))
const canReport = computed(() => sel.value && sel.value.status === 'open' && !isMoneyOnly(sel.value) && (isOwnDebt.value || isAdmin.value))

const fmt = (d) => (d ? new Date(d).toLocaleString('es', { dateStyle: 'short', timeStyle: 'short' }) : '—')
const fmtQty = (v, kind) => (kind === 'cash_shortage' ? biz.money(v) : `${+v} u.`)

async function loadFindings() {
  // admins review pending cases (or all when viewing "Todas"); workers see their own, with their status
  const st = isAdmin.value && status.value === 'open' ? 'pending' : 'all'
  const r = await attempt(() => biz.get('shift-findings', { status: st }))
  if (r) findings.value = r
}

function openDecide(f, apply) {
  decide.f = f
  decide.apply = apply
  decide.note = ''
}

async function sendDecision() {
  if (!decide.f) return
  busy.value = true
  const r = await attempt(
    () => biz.post(`shift-findings/${decide.f.id}/decide`, { apply: decide.apply, note: decide.note || undefined }),
    decide.apply ? 'Deuda aplicada' : 'Caso descartado',
  )
  busy.value = false
  if (r === undefined) return
  decide.f = null
  await Promise.all([load(), loadFindings()])
}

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
watch(status, loadFindings)
onMounted(() => { load(); loadFindings() })
</script>

<style scoped>
.info-banner { background: #eff6ff; border-color: #bfdbfe; margin-bottom: 1rem; line-height: 1.45; }
.top { align-items: start; }
.workers { display: grid; gap: .4rem; margin-top: .6rem; }
.worker { display: flex; gap: .6rem; align-items: center; flex-wrap: wrap; text-align: left; padding: .5rem .7rem; border: 1px solid var(--border, #e2e8f0); border-radius: 8px; background: #fff; cursor: pointer; font: inherit; min-width: 0; }
.worker:hover, .worker.active { background: #fef3c7; border-color: #fcd34d; }
.worker .wname { flex: 1; min-width: 0; overflow-wrap: anywhere; font-weight: 600; }
.findings { margin-top: 1rem; display: grid; gap: .8rem; }
.findings h2 { margin: 0; }
.finding { display: grid; gap: .6rem; min-width: 0; border-color: #fde68a; }
.expl { margin: 0; overflow-wrap: anywhere; }
.overdue { color: #b91c1c; font-weight: 600; }
.note-danger { background: #fef2f2; color: #991b1b; }
.detail { min-width: 0; }
.detail h3 { margin: 1rem 0 .4rem; font-size: 1rem; }
.note { margin-top: .6rem; padding: .5rem .7rem; background: #f8fafc; border-radius: 8px; font-size: .9rem; overflow-wrap: anywhere; }
.action { margin-top: 1rem; padding-top: .8rem; border-top: 1px solid #e2e8f0; display: grid; gap: .6rem; }
.action h3 { margin: 0; }
.action p { margin: 0; }
</style>
