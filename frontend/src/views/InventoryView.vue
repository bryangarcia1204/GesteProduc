<template>
  <div class="page">
    <div class="page-head">
      <h1>Inventario</h1>
      <span class="spacer" />
      <div class="tabs">
        <button class="tab" :class="{ active: tab === 'stock' }" @click="tab = 'stock'">Existencias</button>
        <button class="tab" :class="{ active: tab === 'moves' }" @click="tab = 'moves'; loadMoves()">Movimientos</button>
        <button class="tab" :class="{ active: tab === 'waste' }" @click="tab = 'waste'; loadWaste()">Merma</button>
      </div>
    </div>

    <div v-if="tab === 'stock'" class="card">
      <div class="row" style="margin-bottom: .8rem">
        <input v-model="search" placeholder="Buscar…" style="max-width: 280px" />
        <select v-model="kind" style="max-width: 160px">
          <option value="all">Todos</option>
          <option value="product">Productos</option>
          <option value="ingredient">Insumos</option>
        </select>
        <label class="check"><input v-model="onlyLow" type="checkbox" /> Solo stock bajo ({{ lowCount }})</label>
        <span class="spacer" />
        <span class="small muted">Valor del inventario (a costo): <strong>{{ biz.money(value) }}</strong></span>
      </div>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Producto</th><th>Categoría</th><th class="num">Stock</th><th class="num">Mínimo</th><th>Estado</th><th class="num">Valor</th><th></th></tr></thead>
          <tbody>
            <tr v-for="p in rows" :key="p.id">
              <td><strong>{{ p.name }}</strong> <span v-if="p.is_ingredient" class="badge">Insumo</span></td>
              <td>{{ p.category?.name || '—' }}</td>
              <td class="num">{{ +p.stock }}{{ uSuffix(p) }}</td>
              <td class="num muted">{{ +p.min_stock }}{{ uSuffix(p) }}</td>
              <td>
                <span v-if="p.stock <= 0" class="badge danger">⛔ Agotado</span>
                <span v-else-if="p.stock <= p.min_stock" class="badge warn">⚠ Bajo</span>
                <span v-else class="badge ok">✔ OK</span>
              </td>
              <td class="num">{{ biz.money(p.stock * (p.cost || 0)) }}<div v-if="p.cost != null" class="small muted">{{ biz.unitCost(p.cost) }} / {{ unitOf(p) }}</div></td>
              <td class="num">
                <button class="btn sm" @click="adjust = { product: p, type: 'in', quantity: 1, reason: '', responsible: '' }">Ajustar</button>
                <button v-if="isAdmin" class="btn sm" style="margin-left: .3rem" @click="openWaste(p)">Registrar merma</button>
              </td>
            </tr>
          </tbody>
        </table>
        <div v-if="!rows.length" class="empty">Sin productos con control de inventario</div>
      </div>
    </div>

    <template v-else-if="tab === 'waste'">
      <form class="row wrange" @submit.prevent="loadWaste(1)">
        <label class="field">Desde<input v-model="wrange.from" type="date" required /></label>
        <label class="field">Hasta<input v-model="wrange.to" type="date" required /></label>
        <button class="btn">Filtrar</button>
        <button type="button" class="btn ghost" @click="thisMonth(); loadWaste(1)">Este mes</button>
      </form>
      <div class="grid grid-tiles">
        <StatTile label="Costo total de merma" :value="biz.money(waste.total_cost || 0)" :hint="range" tone="danger" />
        <StatTile label="Registros" :value="String(waste.count || 0)" hint="Los totales cubren todo el periodo" />
      </div>
      <div v-if="reasonRows.length" class="card table-wrap" style="margin-top: .8rem">
        <h3>Por motivo</h3>
        <table class="table">
          <thead><tr><th>Motivo</th><th class="num">Registros</th><th>Cantidad por unidad</th><th class="num">Costo</th></tr></thead>
          <tbody>
            <tr v-for="r in reasonRows" :key="r.key">
              <td><span class="badge warn">{{ r.label }}</span></td>
              <td class="num">{{ r.count }}</td>
              <td class="small">{{ r.units.map((u) => `${+u.quantity} ${u.unit}`).join(' · ') }}</td>
              <td class="num">{{ biz.money(r.cost) }}</td>
            </tr>
          </tbody>
        </table>
      </div>
      <div class="card table-wrap" style="margin-top: .8rem">
        <div v-if="isAdmin" class="row" style="margin-bottom: .6rem">
          <button class="btn primary" @click="openWaste(null)">Registrar merma</button>
        </div>
        <table class="table">
          <thead><tr><th>Fecha</th><th>Producto</th><th class="num">Cantidad</th><th>Motivo</th><th>Pedido</th><th class="num">Costo</th><th>Notas</th></tr></thead>
          <tbody>
            <tr v-for="w in waste.items" :key="w.id">
              <td class="small">{{ new Date(w.created_at).toLocaleString('es') }}</td>
              <td>{{ w.name }}</td>
              <!-- the unit the merma was recorded in (a later kg → g change of the product does not re-label it) -->
              <td class="num">{{ +w.quantity }}{{ w.unit ? (w.unit !== 'u' ? ` ${w.unit}` : '') : uSuffix(prodById[w.product_id]) }}</td>
              <td><span class="badge warn">{{ WASTE_REASONS[w.reason] || w.reason }}</span></td>
              <td class="small">
                <button v-if="w.order_id && isAdmin" class="btn sm ghost" title="Historial de la orden (ediciones, cocina, anulación)" @click="historyOf = w.order_id">🕘 #{{ w.order_code || w.order_id }}</button>
                <template v-else>{{ w.order_id ? `#${w.order_code || w.order_id}` : '—' }}</template>
              </td>
              <td class="num">{{ biz.money(w.total_cost) }}</td>
              <td class="small muted">
                {{ w.notes }}
                <span v-if="w.source === 'cancelled_order' && w.order_id"> Pedido #{{ w.order_code || w.order_id }} anulado</span>
                <span v-else-if="w.source === 'prep'"> Perdido en preparación: los insumos ya se habían usado y no se cobra a nadie.</span>
                <span v-if="!w.stock_adjusted"> · no ajusta stock</span>
              </td>
            </tr>
          </tbody>
        </table>
        <div v-if="!waste.items.length" class="empty">Sin merma en este periodo</div>
        <div v-if="waste.last_page > 1" class="row pager">
          <button class="btn sm" :disabled="waste.page <= 1" @click="loadWaste(waste.page - 1)">← Anterior</button>
          <span class="small muted">Página {{ waste.page }} de {{ waste.last_page }} · {{ waste.count }} registros</span>
          <button class="btn sm" :disabled="waste.page >= waste.last_page" @click="loadWaste(waste.page + 1)">Siguiente →</button>
        </div>
      </div>
    </template>

    <div v-else class="card table-wrap">
      <table class="table">
        <thead><tr><th>Fecha</th><th>Producto</th><th>Tipo</th><th class="num">Cantidad</th><th class="num">Stock después</th><th>Motivo</th></tr></thead>
        <tbody>
          <tr v-for="m in moves" :key="m.id">
            <td class="small">{{ new Date(m.created_at).toLocaleString('es') }}</td>
            <td>{{ m.product?.name }} <span v-if="m.product?.is_ingredient ?? prodById[m.product_id]?.is_ingredient" class="badge">Insumo</span></td>
            <td><span class="badge">{{ typeLabels[m.type] || m.type }}</span></td>
            <td class="num" :style="{ color: m.quantity < 0 ? 'var(--danger)' : 'var(--ok)' }">{{ m.quantity > 0 ? '+' : '' }}{{ +m.quantity }}{{ uSuffix(prodById[m.product_id] || m.product) }}</td>
            <td class="num">{{ +m.stock_after }}{{ uSuffix(prodById[m.product_id] || m.product) }}</td>
            <td class="small muted">{{ m.reason }}</td>
          </tr>
        </tbody>
      </table>
      <div v-if="!moves.length" class="empty">Sin movimientos</div>
    </div>

    <Modal :open="!!adjust" :title="`Ajustar: ${adjust?.product.name}`" @close="adjust = null">
      <form v-if="adjust" id="aform" class="grid" @submit.prevent="saveAdjust">
        <p class="muted">Stock actual: <strong>{{ +adjust.product.stock }}{{ uSuffix(adjust.product) }}</strong></p>
        <div class="tabs">
          <button v-for="(l, k) in { in: 'Entrada', out: 'Salida', adjust: 'Conteo físico' }" :key="k" type="button" class="tab" :class="{ active: adjust.type === k }" @click="adjust.type = k">{{ l }}</button>
        </div>
        <label class="field">{{ adjust.type === 'adjust' ? 'Cantidad contada' : 'Cantidad' }}{{ uSuffix(adjust.product, true) }}<input v-model.number="adjust.quantity" type="number" step="0.001" min="0" required /></label>
        <label class="field">Motivo<input v-model="adjust.reason" placeholder="Ej. devolución, conteo, consumo interno" /></label>
        <template v-if="adjust.type === 'adjust' && isAdmin">
          <label class="field">Responsable del faltante
            <select v-model="adjust.responsible">
              <option value="">Sin responsable (no genera deuda)</option>
              <option v-for="m in members" :key="m.id" :value="m.id">{{ m.name }}</option>
            </select>
          </label>
          <div v-if="shortage" class="diff bad small">
            Faltan <strong>{{ shortage.qty }}</strong> {{ unitOf(adjust.product) }}. Se registrará una deuda de <strong>{{ biz.money(shortage.amount) }}</strong> a nombre del responsable.
          </div>
        </template>
      </form>
      <template #footer>
        <button class="btn" @click="adjust = null">Cancelar</button>
        <button class="btn primary" form="aform">Guardar</button>
      </template>
    </Modal>

    <Modal :open="!!wform" :title="`Registrar merma${wform?.product ? ': ' + wform.product.name : ''}`" @close="wform = null">
      <form v-if="wform" id="wform" class="grid" @submit.prevent="saveWaste">
        <label v-if="!wform.product" class="field">Producto
          <select v-model="wform.product_id" required>
            <option value="" disabled>Elegir…</option>
            <option v-for="p in tracked" :key="p.id" :value="p.id">{{ p.name }} (stock {{ +p.stock }}{{ uSuffix(p) }})</option>
          </select>
        </label>
        <p v-else class="muted">Stock actual: <strong>{{ +wform.product.stock }}{{ uSuffix(wform.product) }}</strong></p>
        <label class="field">Cantidad{{ uSuffix(selectedWasteProduct, true) }}<input v-model.number="wform.quantity" type="number" step="0.001" min="0.001" required /></label>
        <label class="field">Motivo
          <select v-model="wform.reason"><option v-for="(l, k) in WASTE_REASONS" :key="k" :value="k">{{ l }}</option></select>
        </label>
        <label class="field">Notas (opcional)<input v-model="wform.notes" /></label>
        <p class="small muted">Descuenta el stock y queda registrado como merma (pérdida sin venta).</p>
      </form>
      <template #footer>
        <button class="btn" @click="wform = null">Cancelar</button>
        <button class="btn primary" form="wform">Registrar</button>
      </template>
    </Modal>

    <OrderHistory v-if="isAdmin" :open="!!historyOf" :order-id="historyOf" @close="historyOf = null" />
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useBusiness } from '../stores/business'
import api, { attempt } from '../api'
import { toast } from '../composables/toast'
import Modal from '../components/Modal.vue'
import StatTile from '../components/StatTile.vue'
import OrderHistory from '../components/OrderHistory.vue'

const biz = useBusiness()
const products = ref([])
const moves = ref([])
const tab = ref('stock')
const search = ref('')
const onlyLow = ref(false)
const kind = ref('all')
const adjust = ref(null)
const typeLabels = { in: 'Entrada', out: 'Salida', adjust: 'Conteo', sale: 'Venta', purchase: 'Compra', production: 'Elaboración', return: 'Devolución', waste: 'Merma' }
const WASTE_REASONS = { breakage: 'Rotura', expired: 'Vencido', spoiled: 'Dañado', prep_error: 'Error de preparación', cancelled_order: 'Pedido anulado', other: 'Otro' }
const isAdmin = computed(() => biz.can('owner', 'admin'))
const historyOf = ref(null) // order whose history is open (owner / admin)
const members = ref([])
const waste = ref({ total_cost: 0, count: 0, by_reason: {}, items: [], page: 1, last_page: 1 })
const wform = ref(null)
// periodo de la merma: por defecto el mes en curso (fechas locales, no UTC)
const ymd = (d) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
const wrange = ref({ from: '', to: '' })
function thisMonth() {
  const now = new Date()
  wrange.value = { from: ymd(new Date(now.getFullYear(), now.getMonth(), 1)), to: ymd(now) }
}
thisMonth()
const fmtDay = (s) => (s ? new Date(`${s}T00:00:00`).toLocaleDateString('es', { day: 'numeric', month: 'short', year: 'numeric' }) : '')
const range = computed(() => (waste.value.from ? `Del ${fmtDay(waste.value.from)} al ${fmtDay(waste.value.to)}` : ''))

// cantidades por motivo y unidad (sumar kg con unidades no tiene sentido); el costo sí se suma por motivo
const reasonRows = computed(() =>
  Object.entries(waste.value.by_reason || {}).map(([key, v]) => ({ key, label: WASTE_REASONS[key] || key, count: v.count, units: v.units || [], cost: v.cost })),
)
const shortage = computed(() => {
  const a = adjust.value
  if (!a || a.type !== 'adjust' || !a.responsible) return null
  const missing = +a.product.stock - (a.quantity || 0)
  if (!(missing > 0)) return null
  return { qty: Math.round(missing * 1000) / 1000, amount: missing * (+(a.product.is_ingredient ? a.product.cost : a.product.price) || 0) }
})

const unitOf = (p) => p?.unit || 'u'
// ' g' para insumos; '' para unidades; con paren=true -> ' (g)'
const uSuffix = (p, paren = false) => {
  const u = p?.unit
  if (!u || u === 'u') return ''
  return paren ? ` (${u})` : ` ${u}`
}
const prodById = computed(() => Object.fromEntries(products.value.map((p) => [p.id, p])))
const selectedWasteProduct = computed(() => wform.value?.product || prodById.value[wform.value?.product_id])

const tracked = computed(() => products.value.filter((p) => p.track_stock))
const lowCount = computed(() => tracked.value.filter((p) => p.stock <= p.min_stock).length)
const value = computed(() => tracked.value.reduce((a, p) => a + Math.max(0, p.stock) * (p.cost || 0), 0))
const rows = computed(() => {
  const s = search.value.toLowerCase()
  return tracked.value.filter((p) => (kind.value === 'all' || (kind.value === 'ingredient') === !!p.is_ingredient) && (!onlyLow.value || p.stock <= p.min_stock) && (!s || p.name.toLowerCase().includes(s)))
})

const load = async () => { products.value = await biz.get('products') }
const loadMoves = async () => { moves.value = await biz.get('inventory/movements') }

async function loadWaste(page = 1) {
  const r = await attempt(() => biz.get('inventory/waste', { from: wrange.value.from, to: wrange.value.to, page, per_page: 50 }))
  if (r) waste.value = r
}

async function saveAdjust() {
  const a = adjust.value
  const body = { type: a.type, quantity: a.quantity, reason: a.reason }
  if (a.type === 'adjust' && a.responsible) body.responsible_user_id = a.responsible
  const hadShortage = !!shortage.value
  const r = await attempt(() => biz.post(`products/${a.product.id}/stock`, body), 'Inventario actualizado')
  if (r) {
    adjust.value = null
    load()
    if (hadShortage) toast('Se asignó una deuda por el faltante al responsable del conteo', 'info', 5000)
  }
}

function openWaste(p) {
  wform.value = { product: p, product_id: p?.id || '', quantity: 1, reason: 'breakage', notes: '' }
}
async function saveWaste() {
  const w = wform.value
  const body = { quantity: w.quantity, reason: w.reason }
  if (w.notes) body.notes = w.notes
  const r = await attempt(() => biz.post(`products/${w.product_id}/waste`, body), 'Merma registrada')
  if (r) { wform.value = null; load(); loadWaste() }
}

onMounted(() => {
  load()
  if (isAdmin.value) api.get(`/businesses/${biz.slug}/members`).then((r) => { members.value = r.data }).catch(() => {})
})
</script>

<style scoped>
.diff { padding: .6rem; border-radius: 8px; }
.diff.bad { background: #fee2e2; }
.wrange { gap: .6rem; align-items: flex-end; flex-wrap: wrap; margin-bottom: .8rem; }
.wrange .field { min-width: 150px; }
.pager { gap: .6rem; justify-content: center; margin-top: .6rem; }
</style>
