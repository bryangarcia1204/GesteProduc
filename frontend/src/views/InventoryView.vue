<template>
  <div class="page">
    <div class="page-head">
      <h1>Inventario</h1>
      <span class="spacer" />
      <div class="tabs">
        <button class="tab" :class="{ active: tab === 'stock' }" @click="tab = 'stock'">Existencias</button>
        <button class="tab" :class="{ active: tab === 'moves' }" @click="tab = 'moves'; loadMoves()">Movimientos</button>
      </div>
    </div>

    <div v-if="tab === 'stock'" class="card">
      <div class="row" style="margin-bottom: .8rem">
        <input v-model="search" placeholder="Buscar…" style="max-width: 280px" />
        <label class="check"><input v-model="onlyLow" type="checkbox" /> Solo stock bajo ({{ lowCount }})</label>
        <span class="spacer" />
        <span class="small muted">Valor del inventario (a costo): <strong>{{ biz.money(value) }}</strong></span>
      </div>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Producto</th><th>Categoría</th><th class="num">Stock</th><th class="num">Mínimo</th><th>Estado</th><th class="num">Valor</th><th></th></tr></thead>
          <tbody>
            <tr v-for="p in rows" :key="p.id">
              <td><strong>{{ p.name }}</strong></td>
              <td>{{ p.category?.name || '—' }}</td>
              <td class="num">{{ +p.stock }}</td>
              <td class="num muted">{{ +p.min_stock }}</td>
              <td>
                <span v-if="p.stock <= 0" class="badge danger">⛔ Agotado</span>
                <span v-else-if="p.stock <= p.min_stock" class="badge warn">⚠ Bajo</span>
                <span v-else class="badge ok">✔ OK</span>
              </td>
              <td class="num">{{ biz.money(p.stock * p.cost) }}</td>
              <td class="num"><button class="btn sm" @click="adjust = { product: p, type: 'in', quantity: 1, reason: '' }">Ajustar</button></td>
            </tr>
          </tbody>
        </table>
        <div v-if="!rows.length" class="empty">Sin productos con control de inventario</div>
      </div>
    </div>

    <div v-else class="card table-wrap">
      <table class="table">
        <thead><tr><th>Fecha</th><th>Producto</th><th>Tipo</th><th class="num">Cantidad</th><th class="num">Stock después</th><th>Motivo</th></tr></thead>
        <tbody>
          <tr v-for="m in moves" :key="m.id">
            <td class="small">{{ new Date(m.created_at).toLocaleString('es') }}</td>
            <td>{{ m.product?.name }}</td>
            <td><span class="badge">{{ typeLabels[m.type] || m.type }}</span></td>
            <td class="num" :style="{ color: m.quantity < 0 ? 'var(--danger)' : 'var(--ok)' }">{{ m.quantity > 0 ? '+' : '' }}{{ +m.quantity }}</td>
            <td class="num">{{ +m.stock_after }}</td>
            <td class="small muted">{{ m.reason }}</td>
          </tr>
        </tbody>
      </table>
      <div v-if="!moves.length" class="empty">Sin movimientos</div>
    </div>

    <Modal :open="!!adjust" :title="`Ajustar: ${adjust?.product.name}`" @close="adjust = null">
      <form v-if="adjust" id="aform" class="grid" @submit.prevent="saveAdjust">
        <p class="muted">Stock actual: <strong>{{ +adjust.product.stock }}</strong></p>
        <div class="tabs">
          <button v-for="(l, k) in { in: 'Entrada', out: 'Salida / merma', adjust: 'Conteo físico' }" :key="k" type="button" class="tab" :class="{ active: adjust.type === k }" @click="adjust.type = k">{{ l }}</button>
        </div>
        <label class="field">{{ adjust.type === 'adjust' ? 'Cantidad contada' : 'Cantidad' }}<input v-model.number="adjust.quantity" type="number" step="0.001" min="0" required /></label>
        <label class="field">Motivo<input v-model="adjust.reason" placeholder="Ej. merma, devolución, conteo" /></label>
      </form>
      <template #footer>
        <button class="btn" @click="adjust = null">Cancelar</button>
        <button class="btn primary" form="aform">Guardar</button>
      </template>
    </Modal>
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useBusiness } from '../stores/business'
import { attempt } from '../api'
import Modal from '../components/Modal.vue'

const biz = useBusiness()
const products = ref([])
const moves = ref([])
const tab = ref('stock')
const search = ref('')
const onlyLow = ref(false)
const adjust = ref(null)
const typeLabels = { in: 'Entrada', out: 'Salida', adjust: 'Conteo', sale: 'Venta', purchase: 'Compra', return: 'Devolución' }

const tracked = computed(() => products.value.filter((p) => p.track_stock))
const lowCount = computed(() => tracked.value.filter((p) => p.stock <= p.min_stock).length)
const value = computed(() => tracked.value.reduce((a, p) => a + Math.max(0, p.stock) * p.cost, 0))
const rows = computed(() => {
  const s = search.value.toLowerCase()
  return tracked.value.filter((p) => (!onlyLow.value || p.stock <= p.min_stock) && (!s || p.name.toLowerCase().includes(s)))
})

const load = async () => { products.value = await biz.get('products') }
const loadMoves = async () => { moves.value = await biz.get('inventory/movements') }

async function saveAdjust() {
  const a = adjust.value
  const r = await attempt(() => biz.post(`products/${a.product.id}/stock`, { type: a.type, quantity: a.quantity, reason: a.reason }), 'Inventario actualizado')
  if (r) { adjust.value = null; load() }
}

onMounted(load)
</script>
