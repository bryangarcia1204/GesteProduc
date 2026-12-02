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
      Si pagaste con tarjeta o transferencia, regístralo desde el detalle con la referencia (y el comprobante si lo tienes): la deuda baja cuando el dueño/administrador lo confirme.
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

    <SuspiciousCancels v-if="isAdmin" />

    <!-- card / transfer payments waiting for an owner/admin confirmation -->
    <section v-if="isAdmin && pendingPayments.length" class="findings">
      <h2>Pagos por confirmar</h2>
      <div v-for="p in pendingPayments" :key="p.id" class="card finding">
        <div class="row" style="flex-wrap: wrap">
          <strong>{{ p.debtor_name }}</strong>
          <span class="badge">{{ PAY_METHODS[p.method] || p.method }}</span>
          <span class="muted small">{{ fmt(p.created_at) }}<template v-if="p.registered_by_name && p.user_id !== p.debtor_id"> · registró {{ p.registered_by_name }}</template></span>
          <span class="spacer" />
          <strong class="num">{{ biz.money(p.amount) }}</strong>
        </div>
        <p class="small expl"><strong>Deuda:</strong> {{ p.debt_concept || `#${p.debt_id}` }} · saldo {{ biz.money(p.debt_balance || 0) }}</p>
        <p class="small expl"><strong>Referencia:</strong> {{ p.notes || '—' }}</p>
        <div class="row" style="flex-wrap: wrap">
          <button v-if="p.has_proof" type="button" class="btn sm" @click="downloadProof(p.debt_id, p)">Ver comprobante</button>
          <span v-else class="muted small">Sin comprobante adjunto</span>
          <span class="spacer" />
          <template v-if="canReviewPayment(p.debtor_id)">
            <button class="btn sm ok" :disabled="busy" @click="confirmPayment(p.debt_id, p)">Confirmar</button>
            <button class="btn sm danger" :disabled="busy" @click="rejectPayment(p.debt_id, p)">Rechazar</button>
          </template>
          <span v-else class="muted small">Es tu propia deuda: debe confirmarlo otro administrador o el dueño.</span>
        </div>
      </div>
    </section>

    <!-- shift close cases: admin reviews, workers see their own -->
    <section v-if="findings.length" class="findings">
      <h2>{{ isAdmin ? 'Cierres de turno por revisar' : 'Tus casos de cierre' }}</h2>
      <div v-for="f in findings" :key="f.id" class="card finding">
        <div class="row" style="flex-wrap: wrap">
          <strong v-if="isAdmin">{{ f.user_name }}</strong>
          <span class="badge">Orden {{ f.details?.code || `#${f.order_id}` }}</span>
          <button v-if="isAdmin && f.order_id" class="btn sm ghost" title="Historial de la orden (ediciones, cocina, anulación)" @click="historyOf = f.order_id">🕘 Historial</button>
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
                <div v-if="d.pending_amount > 0" class="small muted">{{ biz.money(d.pending_amount) }} por confirmar</div>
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
        <p style="margin: .6rem 0 0">
          <strong>{{ sel.concept }}</strong><span v-if="isAdmin" class="muted"> · {{ sel.user_name }}</span>
          <button v-if="isAdmin && sel.order_id" class="btn sm ghost" style="margin-left: .4rem" title="Historial de la orden (ediciones, cocina, anulación)" @click="historyOf = sel.order_id">🕘 Historial de la orden</button>
        </p>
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

        <div v-if="sel.details?.outflows?.length" class="table-wrap">
          <strong class="small">Salidas de efectivo del turno</strong>
          <table class="table small">
            <thead><tr><th>Hora</th><th>Motivo</th><th>Quién</th><th class="num">Monto</th></tr></thead>
            <tbody>
              <tr v-for="(m, i) in sel.details.outflows" :key="m.id || i">
                <td>{{ fmt(m.created_at) }}</td><td>{{ m.reason || '—' }}</td><td>{{ m.user_name || '—' }}</td>
                <td class="num">{{ biz.money(m.amount) }}</td>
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
              <thead><tr><th>Fecha</th><th>Método</th><th>Referencia</th><th>Estado</th><th class="num">Monto</th><th /></tr></thead>
              <tbody>
                <tr v-for="(p, i) in sel.payments" :key="p.id || i">
                  <td>{{ fmt(p.created_at) }}</td><td>{{ PAY_METHODS[p.method] || p.method }}</td>
                  <td class="ref">{{ p.notes || '—' }}</td>
                  <td>
                    <span class="badge" :class="PAYMENT_STATUS[p.status || 'confirmed']?.tone">{{ PAYMENT_STATUS[p.status || 'confirmed']?.label }}</span>
                    <div v-if="p.status === 'rejected' && p.review_note" class="small muted ref">Motivo: {{ p.review_note }}</div>
                  </td>
                  <td class="num">{{ biz.money(p.amount) }}</td>
                  <td class="num">
                    <div class="row pay-actions">
                      <button v-if="p.has_proof" type="button" class="btn sm" @click="downloadProof(sel.id, p)">Comprobante</button>
                      <template v-if="p.status === 'pending' && isAdmin && canReviewPayment(sel.user_id)">
                        <button type="button" class="btn sm ok" :disabled="busy" @click="confirmPayment(sel.id, p)">Confirmar</button>
                        <button type="button" class="btn sm danger" :disabled="busy" @click="rejectPayment(sel.id, p)">Rechazar</button>
                      </template>
                    </div>
                  </td>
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

        <p v-if="sel.pending_amount > 0" class="note small">
          <strong>{{ biz.money(sel.pending_amount) }}</strong> en pagos pendientes de confirmación: no se descuentan del saldo hasta que el dueño/administrador los confirme.
        </p>

        <!-- payment: owner/admin settle at once; the debtor (or an admin paying their own debt) reports a card/transfer payment -->
        <form v-if="canPay" class="action" @submit.prevent="pay">
          <h3>{{ canSettle ? 'Registrar pago' : 'Informar pago con tarjeta o transferencia' }}</h3>
          <p v-if="!canSettle" class="muted small">Quedará <strong>pendiente de confirmación</strong>: la deuda baja cuando el dueño/administrador lo confirme. El efectivo se entrega en caja a un administrador.</p>
          <div class="form-grid">
            <label class="field">Monto<input v-model.number="payForm.amount" type="number" min="0.01" step="0.01" :max="payable" required /></label>
            <label class="field">Método
              <select v-model="payForm.method"><option v-for="(l, k) in payMethods" :key="k" :value="k">{{ l }}</option></select>
            </label>
          </div>
          <label class="field">{{ payForm.method === 'cash' ? 'Notas' : 'Referencia del pago (obligatoria)' }}<input v-model="payForm.notes" :required="payForm.method !== 'cash'" maxlength="190" placeholder="Nº de operación o comprobante" /></label>
          <label v-if="payForm.method !== 'cash'" class="field">Comprobante (opcional: imagen o PDF, máx. 5 MB)
            <input :key="proofKey" type="file" accept="image/*,application/pdf" @change="onProof" />
          </label>
          <p v-if="payForm.method === 'cash'" class="muted small">El pago en efectivo requiere una caja abierta y entra a la caja como entrada de efectivo.</p>
          <button class="btn primary" :disabled="busy || payable <= 0">{{ canSettle ? 'Registrar pago' : 'Enviar para confirmación' }}</button>
        </form>

        <!-- admin actions -->
        <template v-if="canSettle">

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
        <p v-else-if="isAdmin && isOpenDebt" class="muted small">No puedes saldar tu propia deuda; solo el dueño puede hacerlo. Puedes informar un pago con tarjeta o transferencia para que otro administrador o el dueño lo confirme.</p>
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

    <OrderHistory v-if="isAdmin" :open="!!historyOf" :order-id="historyOf" @close="historyOf = null" />
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useBusiness } from '../stores/business'
import { useAuth } from '../stores/auth'
import api, { attempt } from '../api'
import { toast } from '../composables/toast'
import { PAY_METHODS } from '../modules'
import Modal from '../components/Modal.vue'
import StatTile from '../components/StatTile.vue'
import SuspiciousCancels from '../components/SuspiciousCancels.vue'
import OrderHistory from '../components/OrderHistory.vue'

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
const PAYMENT_STATUS = {
  confirmed: { label: 'Confirmado', tone: 'ok' },
  pending: { label: 'Pendiente de confirmación', tone: 'warn' },
  rejected: { label: 'Rechazado', tone: 'danger' },
}

const isAdmin = computed(() => biz.can('owner', 'admin'))
const historyOf = ref(null) // order whose history is open (owner / admin)
const status = ref('open')
const userFilter = ref(null)
const debts = ref([])
const loaded = ref(false)
const summary = reactive({ total: 0, by_user: [] })
const sel = ref(null)
const busy = ref(false)
const payForm = reactive({ amount: 0, method: 'cash', notes: '', proof: null })
const proofKey = ref(0) // re-mounts the file input to clear it
const pendingPayments = ref([])
const reportNote = ref('')
const validateNote = ref('')
const rejectNote = ref('')
const findings = ref([])
const decide = reactive({ f: null, apply: false, note: '' })

const isOpenDebt = computed(() => sel.value && ['open', 'recovery_reported'].includes(sel.value.status))
const isOwnDebt = computed(() => sel.value && sel.value.user_id === auth.user?.id)
// the server forbids settling your own debt unless you are the owner
const canSettle = computed(() => isAdmin.value && !(isOwnDebt.value && biz.role !== 'owner'))
// the debtor (or an admin, for their own debt) may report a card/transfer payment that waits for a confirmation
const canPay = computed(() => isOpenDebt.value && (canSettle.value || isOwnDebt.value))
const payMethods = computed(() => (canSettle.value ? METHODS : { card: METHODS.card, transfer: METHODS.transfer }))
// what can still be paid: the balance minus what is already waiting for a confirmation
const payable = computed(() => (sel.value ? Math.max(0, Math.round((sel.value.balance - (sel.value.pending_amount || 0)) * 100) / 100) : 0))
const canReviewPayment = (debtorId) => isAdmin.value && (debtorId !== auth.user?.id || biz.role === 'owner')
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
    const pp = await attempt(() => biz.get('debts/pending-payments'))
    if (pp) pendingPayments.value = pp
  }
  // keep the open modal in sync with fresh data
  if (sel.value) {
    const fresh = debts.value.find((x) => x.id === sel.value.id)
    if (fresh) sel.value = fresh
    else sel.value = null
  }
}

function resetPayForm() {
  payForm.amount = payable.value
  payForm.method = canSettle.value ? 'cash' : 'transfer'
  payForm.notes = ''
  payForm.proof = null
  proofKey.value++
}

function openDetail(d) {
  sel.value = d
  resetPayForm()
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
  if (sel.value) resetPayForm() // the modal stays open after a partial payment
}

function onProof(e) {
  const file = e.target.files?.[0] || null
  if (file && file.size > 5 * 1024 * 1024) {
    alert('El comprobante no puede pesar más de 5 MB.')
    e.target.value = ''
    payForm.proof = null
    return
  }
  payForm.proof = file
}

const pay = () => {
  const body = new FormData()
  body.append('amount', payForm.amount)
  body.append('method', payForm.method)
  if (payForm.notes) body.append('notes', payForm.notes)
  if (payForm.proof && payForm.method !== 'cash') body.append('proof', payForm.proof)
  return run(() => biz.post(`debts/${sel.value.id}/payments`, body), canSettle.value ? 'Pago registrado' : 'Pago enviado: queda pendiente de confirmación')
}
const confirmPayment = (debtId, p) => {
  if (!confirm(`¿Confirmas que recibiste ${biz.money(p.amount)} (${PAY_METHODS[p.method] || p.method}, ref. ${p.notes || '—'})? Se descontará de la deuda.`)) return
  return run(() => biz.post(`debts/${debtId}/payments/${p.id}/confirm`, {}), 'Pago confirmado')
}
const rejectPayment = (debtId, p) => {
  const note = prompt('Motivo del rechazo (obligatorio):')
  if (!note || !note.trim()) return
  return run(() => biz.post(`debts/${debtId}/payments/${p.id}/reject`, { note: note.trim() }), 'Pago rechazado')
}
// the proof is private: downloaded with the session token, then opened from memory
async function downloadProof(debtId, p) {
  try {
    const r = await api.get(biz.url(`debts/${debtId}/payments/${p.id}/proof`), { responseType: 'blob' })
    const url = URL.createObjectURL(r.data)
    const w = window.open(url, '_blank')
    if (!w) {
      const a = document.createElement('a')
      a.href = url
      a.download = p.proof_name || 'comprobante'
      a.click()
    }
    setTimeout(() => URL.revokeObjectURL(url), 60000)
  } catch (e) {
    toast(e?.response?.status === 403 ? 'No puedes ver este comprobante.' : 'No se pudo descargar el comprobante.', 'error')
  }
}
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
.ref { overflow-wrap: anywhere; max-width: 16rem; }
.pay-actions { gap: .3rem; justify-content: flex-end; flex-wrap: wrap; }
</style>
