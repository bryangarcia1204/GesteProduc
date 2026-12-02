<template>
  <div class="page">
    <div class="page-head">
      <h1>Caja</h1>
      <span v-if="s" class="badge ok">Abierta desde {{ fmt(s.opened_at) }}</span>
      <span v-else-if="loaded" class="badge danger">Cerrada</span>
    </div>

    <div v-if="loaded && !s" class="card openbox">
      <h2>Abrir caja</h2>
      <form class="row" @submit.prevent="open">
        <label class="field" style="flex: 1">Fondo inicial (efectivo en caja)<input v-model.number="opening" type="number" min="0" step="0.01" required /></label>
        <button class="btn primary lg" style="align-self: flex-end">Abrir caja</button>
      </form>
    </div>

    <template v-if="s">
      <div class="grid grid-tiles">
        <StatTile label="Fondo inicial" :value="biz.money(s.opening_amount)" />
        <StatTile label="Ventas del turno" :value="biz.money(s.sales_total)" :hint="Object.entries(s.sales_by_method).map(([m, v]) => `${PAY_METHODS[m]}: ${biz.money(v.total)}`).join(' · ') || 'Sin ventas'" />
        <StatTile label="Entradas / salidas" :value="`${biz.money(s.cash_in)} / ${biz.money(s.cash_out)}`" />
        <StatTile label="Efectivo esperado" :value="biz.money(s.expected_cash)" />
      </div>
      <div class="grid grid-2" style="margin-top: 1rem">
        <div class="card">
          <h2>Entrada / salida de efectivo</h2>
          <form class="grid" @submit.prevent="move">
            <div class="tabs">
              <button type="button" class="tab" :class="{ active: mv.type === 'in' }" @click="mv.type = 'in'">Entrada</button>
              <button type="button" class="tab" :class="{ active: mv.type === 'out' }" @click="mv.type = 'out'">Salida / gasto</button>
            </div>
            <div class="form-grid">
              <label class="field">Monto<input v-model.number="mv.amount" type="number" min="0.01" step="0.01" required /></label>
              <label class="field">Motivo<input v-model="mv.reason" required placeholder="Ej. compra de hielo" /></label>
            </div>
            <button class="btn">Registrar</button>
          </form>
          <div v-if="s.movements.length" class="table-wrap" style="margin-top: 1rem"><table class="table small"><tbody>
            <tr v-for="m in s.movements" :key="m.id">
              <td>{{ fmt(m.created_at) }}</td><td>{{ m.reason }}</td>
              <td class="num" :style="{ color: m.type === 'in' ? 'var(--ok)' : 'var(--danger)' }">{{ m.type === 'in' ? '+' : '−' }}{{ biz.money(m.amount) }}</td>
            </tr>
          </tbody></table></div>
        </div>
        <div class="card">
          <h2>Cerrar turno</h2>
          <form class="grid" @submit.prevent="startClose">
            <label class="field">Efectivo contado<input v-model.number="closing" type="number" min="0" step="0.01" required /></label>
            <div v-if="hasClosing" class="diff" :class="diff === 0 ? 'ok' : diff > 0 ? 'info' : 'bad'">
              Diferencia: <strong>{{ diff > 0 ? '+' : '' }}{{ biz.money(diff) }}</strong>
              {{ diff === 0 ? '✔ Cuadra' : diff > 0 ? '(sobrante)' : '(faltante)' }}
              <div v-if="diff < 0" class="small" style="margin-top: .3rem">El faltante se registrará como una deuda a nombre del trabajador responsable del turno.</div>
            </div>
            <label v-if="isAdmin" class="field">Responsable del turno
              <select v-model="responsible">
                <option value="">Quien abrió el turno (por defecto)</option>
                <option v-for="m in members" :key="m.id" :value="m.id">{{ m.name }}</option>
              </select>
            </label>
            <label class="field">Notas<textarea v-model="notes" rows="2" /></label>
            <button class="btn primary" :disabled="!hasClosing || loadingSheet">{{ loadingSheet ? 'Cargando…' : 'Cerrar turno…' }}</button>
            <div class="muted small">El cierre incluye el conteo a ciegas del inventario y la revisión de las órdenes abiertas.</div>
          </form>
        </div>
      </div>
    </template>

    <div class="card" style="margin-top: 1rem">
      <h2>Historial de cierres</h2>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Apertura</th><th>Cierre</th><th class="num">Ventas</th><th class="num">Esperado</th><th class="num">Contado</th><th class="num">Diferencia</th></tr></thead>
          <tbody>
            <tr v-for="h in history" :key="h.id">
              <td>{{ fmt(h.opened_at) }}</td><td>{{ fmt(h.closed_at) }}</td>
              <td class="num">{{ biz.money(h.sales_total) }}</td>
              <td class="num">{{ biz.money(h.expected_cash) }}</td>
              <td class="num">{{ biz.money(h.closing_amount) }}</td>
              <td class="num"><span class="badge" :class="h.difference === 0 ? 'ok' : h.difference > 0 ? 'info' : 'danger'">{{ biz.money(h.difference) }}</span></td>
            </tr>
          </tbody>
        </table>
        <div v-if="!history.length" class="empty small">Sin cierres anteriores</div>
      </div>
    </div>

    <!-- Cierre de turno -->
    <Modal :open="showClose" title="Cierre de turno" width="960px" @close="showClose = false">
      <div v-if="sheet" class="grid" style="gap: 1.2rem">
        <section v-if="sheet.orders.length">
          <h3>A. Órdenes abiertas</h3>
          <div class="diff bad small" style="margin-bottom: .6rem">
            <strong>Atención:</strong> cerrar el turno con órdenes abiertas tiene consecuencias. Las marchadas sin cobrar se cargan como deuda al responsable del turno
            (salvo que un administrador las deje para el siguiente turno) y las que quedaron sin marchar las revisará el dueño o administrador.
          </div>
          <div class="table-wrap">
            <table class="table small">
              <thead><tr><th>Orden</th><th>Tipo / mesa / cliente</th><th class="num">Total</th><th>Situación</th></tr></thead>
              <tbody>
                <tr v-for="o in sheet.orders" :key="o.id">
                  <td><strong>{{ o.code }}</strong><div class="muted small">{{ o.items }} línea(s)</div></td>
                  <td>
                    {{ orderLabel(o) }}
                  </td>
                  <td class="num">{{ biz.money(o.total) }}<div v-if="o.kind === 'marchada'" class="muted small">marchado {{ biz.money(o.fired_total) }}</div></td>
                  <td>
                    <template v-if="o.kind === 'credit'">
                      <span class="badge info">Deuda del cliente: sigue abierta</span>
                    </template>
                    <template v-else-if="o.kind === 'marchada'">
                      <span class="badge danger">Marchada sin cobrar: se cobra al responsable</span>
                      <label v-if="isAdmin" class="row small" style="margin-top: .4rem; gap: .4rem">
                        <input v-model="carry" type="checkbox" :value="o.id" /> Dejar para el siguiente turno
                      </label>
                    </template>
                    <template v-else>
                      <span class="badge warn">Sin marchar</span>
                      <label class="field small" style="margin-top: .4rem">Explica por qué quedó sin marchar
                        <textarea v-model="explanations[o.id]" rows="2" required />
                      </label>
                      <div class="muted small">El dueño o administrador decidirá si se te cobra.</div>
                    </template>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <label class="row" style="gap: .5rem; margin-top: .6rem"><input v-model="consequences" type="checkbox" /> <strong>Entiendo las consecuencias</strong></label>
        </section>

        <section>
          <h3>{{ sheet.orders.length ? 'B. ' : 'A. ' }}Conteo de inventario (a ciegas)</h3>
          <p class="muted small" style="margin-top: 0">Cuenta lo que hay en el estante. No se muestra lo que dice el sistema.</p>
          <div v-if="isAdmin" class="row" style="gap: 1rem; flex-wrap: wrap; margin-bottom: .6rem">
            <label class="row small" style="gap: .4rem"><input v-model="skipCount" type="checkbox" /> Omitir el conteo de inventario</label>
            <label class="field" style="min-width: 220px">Plazo de devolución del producto (días)
              <input v-model.number="returnDays" type="number" min="1" max="60" step="1" />
            </label>
          </div>
          <div class="row" style="gap: .8rem; flex-wrap: wrap; margin-bottom: .5rem">
            <input v-model="filter" type="search" placeholder="Buscar producto…" style="max-width: 260px" :disabled="skipCount" />
            <span class="spacer" />
            <span v-if="!skipCount" class="small" :class="uncounted ? 'muted' : ''">
              <strong>{{ countedN }}</strong> de {{ sheet.products.length }} contados<template v-if="uncounted"> · {{ uncounted }} sin contar</template><template v-else> ✔</template>
            </span>
            <span v-else class="badge warn">Conteo omitido</span>
          </div>
          <div class="table-wrap" :class="{ dim: skipCount }" style="max-height: 340px; overflow: auto">
            <table class="table small">
              <thead><tr><th>Producto</th><th>Unidad</th><th class="num" style="width: 140px">Contado</th></tr></thead>
              <tbody>
                <tr v-for="p in visibleProducts" :key="p.id">
                  <td>{{ p.name }} <span v-if="p.is_ingredient" class="badge">insumo</span></td>
                  <td>{{ p.unit || '—' }}</td>
                  <td class="num"><input v-model.number="counts[p.id]" type="number" min="0" step="any" :disabled="skipCount" style="width: 110px; text-align: right" :class="{ missing: !skipCount && !isNum(counts[p.id]) }" /></td>
                </tr>
              </tbody>
            </table>
            <div v-if="!visibleProducts.length" class="empty small">{{ sheet.products.length ? 'Sin coincidencias' : 'No hay productos con control de inventario' }}</div>
          </div>
        </section>

        <section>
          <h3>{{ sheet.orders.length ? 'C. ' : 'B. ' }}Efectivo</h3>
          <div class="small">Contado: <strong>{{ biz.money(closing) }}</strong> · Diferencia: <strong>{{ diff > 0 ? '+' : '' }}{{ biz.money(diff) }}</strong></div>
        </section>
      </div>
      <template #footer>
        <span v-if="blocker" class="muted small" style="margin-right: .8rem">{{ blocker }}</span>
        <button class="btn" :disabled="submitting" @click="showClose = false">Cancelar</button>
        <button class="btn primary" :disabled="!!blocker || submitting" @click="submitClose">{{ submitting ? 'Cerrando…' : 'Confirmar cierre' }}</button>
      </template>
    </Modal>

    <!-- Resultado -->
    <Modal :open="!!result" title="Resultado del cierre" width="960px" @close="result = null">
      <div v-if="result" class="grid" style="gap: 1rem">
        <div class="diff" :class="cashDiff === 0 ? 'ok' : cashDiff > 0 ? 'info' : 'bad'">
          Efectivo: diferencia <strong>{{ cashDiff > 0 ? '+' : '' }}{{ biz.money(cashDiff) }}</strong>
          {{ cashDiff === 0 ? '✔ Cuadra' : cashDiff > 0 ? '(sobrante)' : '(faltante, registrado como deuda)' }}
        </div>

        <div v-if="orderSummary.length" class="small">
          <strong>Órdenes abiertas:</strong>
          <ul style="margin: .3rem 0 0 1.2rem; padding: 0"><li v-for="x in orderSummary" :key="x">{{ x }}</li></ul>
        </div>

        <div v-if="result.findings?.length" class="diff info small">
          {{ result.findings.length }} orden(es) sin marchar pendientes de revisión del administrador.
        </div>

        <div v-if="result.reconciliation?.length">
          <strong>Conciliación de inventario</strong>
          <div class="table-wrap" style="max-height: 320px; overflow: auto; margin-top: .4rem">
            <table class="table small">
              <thead><tr><th>Producto</th><th class="num">Apertura</th><th class="num">Ventas / consumo</th><th class="num">Otros mov.</th><th class="num">Esperado</th><th class="num">Contado</th><th class="num">Diferencia</th></tr></thead>
              <tbody>
                <tr v-for="r in result.reconciliation" :key="r.product_id">
                  <td>{{ r.name }} <span class="muted small">{{ r.unit }}</span></td>
                  <td class="num">{{ n(r.opening) }}</td>
                  <td class="num">{{ n(sold(r)) }}</td>
                  <td class="num">{{ n(others(r)) }}</td>
                  <td class="num">{{ n(r.expected) }}</td>
                  <td class="num">{{ r.counted == null ? '—' : n(r.counted) }}</td>
                  <td class="num"><span v-if="r.counted != null" class="badge" :class="r.difference === 0 ? 'ok' : r.difference > 0 ? 'info' : 'danger'">{{ r.difference > 0 ? '+' : '' }}{{ n(r.difference) }}</span><span v-else>—</span></td>
                </tr>
              </tbody>
            </table>
          </div>
          <div v-if="shortages" class="diff bad small" style="margin-top: .5rem">
            Los faltantes se registraron como deuda con plazo para devolver el producto{{ dueText ? ` (hasta el ${dueText})` : '' }} o pagarlo.
          </div>
        </div>

        <div v-if="result.debts?.length || result.debt">
          <strong>Deudas generadas</strong>
          <div class="table-wrap" style="margin-top: .4rem">
            <table class="table small">
              <thead><tr><th>Concepto</th><th class="num">Monto</th></tr></thead>
              <tbody>
                <tr v-for="d in allDebts" :key="d.id"><td>{{ d.concept || d.description || d.kind }}</td><td class="num">{{ biz.money(d.amount) }}</td></tr>
              </tbody>
            </table>
          </div>
          <RouterLink :to="{ name: 'debts' }" @click="result = null">Ver deudas</RouterLink>
        </div>
      </div>
      <template #footer><button class="btn primary" @click="result = null">Cerrar</button></template>
    </Modal>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useBusiness } from '../stores/business'
import api, { attempt } from '../api'
import { PAY_METHODS } from '../modules'
import StatTile from '../components/StatTile.vue'
import Modal from '../components/Modal.vue'

const biz = useBusiness()
const s = ref(null)
const loaded = ref(false)
const history = ref([])
const opening = ref(0)
const closing = ref(null)
const notes = ref('')
const responsible = ref('')
const members = ref([])
const isAdmin = computed(() => biz.can('owner', 'admin'))
const mv = reactive({ type: 'out', amount: null, reason: '' })

const fmt = (d) => (d ? new Date(d).toLocaleString('es', { dateStyle: 'short', timeStyle: 'short' }) : '—')
const diff = computed(() => Math.round(((closing.value || 0) - (s.value?.expected_cash || 0)) * 100) / 100)

async function load() {
  const [c, h] = await Promise.all([biz.get('cash/current'), biz.get('cash/history')])
  s.value = c.session
  history.value = h
  loaded.value = true
}
async function open() {
  const r = await attempt(() => biz.post('cash/open', { opening_amount: opening.value }), 'Caja abierta')
  if (r) s.value = r.session
}
async function move() {
  const r = await attempt(() => biz.post('cash/movement', mv), 'Movimiento registrado')
  if (r) { s.value = r.session; mv.amount = null; mv.reason = '' }
}
const hasClosing = computed(() => closing.value !== null && closing.value !== '' && !Number.isNaN(Number(closing.value)))
const isNum = (v) => v !== '' && v !== null && v !== undefined && !Number.isNaN(Number(v))
const n = (v) => Math.round((Number(v) || 0) * 10000) / 10000

// Cierre de turno
const sheet = ref(null)
const showClose = ref(false)
const loadingSheet = ref(false)
const submitting = ref(false)
const counts = reactive({})
const explanations = reactive({})
const carry = ref([])
const consequences = ref(false)
const skipCount = ref(false)
const returnDays = ref(3)
const filter = ref('')
const result = ref(null)
const usedReturnDays = ref(3)

const visibleProducts = computed(() => {
  const q = filter.value.trim().toLowerCase()
  return (sheet.value?.products || []).filter((p) => !q || p.name.toLowerCase().includes(q))
})
const countedN = computed(() => (sheet.value?.products || []).filter((p) => isNum(counts[p.id])).length)
const uncounted = computed(() => (sheet.value?.products.length || 0) - countedN.value)
const unexplained = computed(() => (sheet.value?.orders || []).filter((o) => o.kind === 'unfired' && !String(explanations[o.id] || '').trim()).length)
const blocker = computed(() => {
  if (!sheet.value) return 'Cargando…'
  if (!hasClosing.value) return 'Falta contar el efectivo'
  if (sheet.value.orders.length && !consequences.value) return 'Confirma que entiendes las consecuencias'
  if (unexplained.value) return `Falta explicar ${unexplained.value} orden(es) sin marchar`
  if (!skipCount.value && uncounted.value) return `${uncounted.value} producto(s) sin contar`
  if (isAdmin.value && !skipCount.value && !(returnDays.value >= 1 && returnDays.value <= 60)) return 'El plazo debe estar entre 1 y 60 días'
  return ''
})

function orderLabel(o) {
  const t = { counter: 'Mostrador', table: 'Mesa', tab: 'Cuenta', delivery: 'Para llevar' }[o.type] || o.type
  return [o.table ? `Mesa ${o.table}` : t, o.tab_name, o.customer && `Cliente: ${o.customer}`].filter(Boolean).join(' · ')
}

async function startClose() {
  if (!hasClosing.value) return
  loadingSheet.value = true
  const r = await attempt(() => biz.get('cash/close-sheet'))
  loadingSheet.value = false
  if (!r) return
  sheet.value = r
  Object.keys(counts).forEach((k) => delete counts[k])
  Object.keys(explanations).forEach((k) => delete explanations[k])
  r.products.forEach((p) => { counts[p.id] = '' })
  carry.value = []
  consequences.value = false
  skipCount.value = false
  filter.value = ''
  returnDays.value = r.default_return_days || 3
  showClose.value = true
}

async function submitClose() {
  if (blocker.value) return
  const body = { closing_amount: closing.value, notes: notes.value }
  if (isAdmin.value && responsible.value) body.responsible_user_id = responsible.value
  if (sheet.value.orders.length) {
    body.force = true
    const ex = {}
    sheet.value.orders.filter((o) => o.kind === 'unfired').forEach((o) => { ex[o.id] = String(explanations[o.id]).trim() })
    body.explanations = ex
    if (isAdmin.value && carry.value.length) body.carry_orders = carry.value
  }
  if (isAdmin.value && skipCount.value) body.skip_count = true
  else body.counts = sheet.value.products.map((p) => ({ product_id: p.id, counted: Number(counts[p.id]) }))
  if (isAdmin.value) body.return_days = Number(returnDays.value)
  submitting.value = true
  const res = await attempt(() => biz.post('cash/close', body))
  submitting.value = false
  if (!res) return
  usedReturnDays.value = body.return_days || sheet.value.default_return_days || 3
  showClose.value = false
  sheet.value = null
  closing.value = null
  notes.value = ''
  responsible.value = ''
  result.value = res
  load()
}

const cashDiff = computed(() => Number(result.value?.session?.difference) || 0)
const sold = (r) => (r.movements?.sale || 0) + (r.movements?.production || 0)
const others = (r) => Object.entries(r.movements || {}).reduce((a, [k, v]) => (k === 'sale' || k === 'production' ? a : a + Number(v || 0)), 0)
const shortages = computed(() => (result.value?.reconciliation || []).some((r) => r.counted != null && r.difference < 0))
const dueText = computed(() => {
  const d = new Date()
  d.setDate(d.getDate() + usedReturnDays.value)
  return d.toLocaleDateString('es', { dateStyle: 'medium' })
})
const allDebts = computed(() => {
  const ds = [...(result.value?.debts || [])]
  const cd = result.value?.debt
  if (cd && !ds.some((d) => d.id === cd.id)) ds.unshift(cd)
  return ds
})
const orderSummary = computed(() => {
  const o = result.value?.orders || {}
  const cnt = (x) => (Array.isArray(x) ? x.length : Number(x) || 0)
  return [
    cnt(o.carried) && `${cnt(o.carried)} dejada(s) para el siguiente turno`,
    cnt(o.charged) && `${cnt(o.charged)} marchada(s) sin cobrar, cargada(s) como deuda al responsable`,
    cnt(o.unfired) && `${cnt(o.unfired)} sin marchar, pendiente(s) de revisión`,
  ].filter(Boolean)
})

onMounted(() => {
  load()
  if (isAdmin.value) api.get(`/businesses/${biz.slug}/members`).then((r) => { members.value = r.data }).catch(() => {})
})
</script>

<style scoped>
.openbox { max-width: 520px; }
.diff { padding: .6rem; border-radius: 8px; }
.dim { opacity: .5; }
input.missing { border-color: var(--danger, #dc2626); }
.diff.ok { background: #dcfce7; } .diff.info { background: #dbeafe; } .diff.bad { background: #fee2e2; }
</style>
