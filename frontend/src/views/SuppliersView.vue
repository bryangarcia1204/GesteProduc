<template>
  <div class="page">
    <div class="page-head">
      <h1>Proveedores y compras</h1>
      <span class="spacer" />
      <div class="tabs">
        <button class="tab" :class="{ active: tab === 'purchases' }" @click="tab = 'purchases'">Compras</button>
        <button class="tab" :class="{ active: tab === 'suppliers' }" @click="tab = 'suppliers'">Proveedores</button>
      </div>
    </div>

    <template v-if="tab === 'purchases'">
      <div class="row" style="margin-bottom: 1rem"><span class="spacer" /><button class="btn primary" @click="newPurchase">＋ Registrar compra</button></div>
      <div class="card table-wrap">
        <table class="table">
          <thead><tr><th>#</th><th>Fecha</th><th>Proveedor</th><th>Referencia</th><th>Productos</th><th class="num">Total</th></tr></thead>
          <tbody>
            <tr v-for="p in purchases" :key="p.id">
              <td>{{ p.id }}</td>
              <td>{{ new Date(p.created_at).toLocaleString('es') }}</td>
              <td>{{ p.supplier?.name || '—' }}</td>
              <td>{{ p.reference || '—' }}</td>
              <td class="small">{{ p.items.map((i) => `${+i.quantity}× ${i.product?.name} a ${biz.unitCost(i.cost)}`).join(', ') }}</td>
              <td class="num"><strong>{{ biz.money(p.total) }}</strong></td>
            </tr>
          </tbody>
        </table>
        <div v-if="!purchases.length" class="empty">Sin compras registradas</div>
      </div>
    </template>

    <template v-else>
      <div class="row" style="margin-bottom: 1rem"><span class="spacer" /><button class="btn primary" @click="sForm = { name: '', contact: '', phone: '', email: '' }">＋ Nuevo proveedor</button></div>
      <div class="card table-wrap">
        <table class="table">
          <thead><tr><th>Proveedor</th><th>Contacto</th><th>Teléfono</th><th>Correo</th><th class="num">Compras</th><th></th></tr></thead>
          <tbody>
            <tr v-for="s in suppliers" :key="s.id">
              <td><strong>{{ s.name }}</strong></td><td>{{ s.contact || '—' }}</td><td>{{ s.phone || '—' }}</td><td>{{ s.email || '—' }}</td>
              <td class="num">{{ s.purchases_count }}</td>
              <td class="num"><button class="btn sm" @click="sForm = { ...s }">Editar</button></td>
            </tr>
          </tbody>
        </table>
        <div v-if="!suppliers.length" class="empty">Sin proveedores</div>
      </div>
    </template>

    <Modal :open="!!sForm" :title="sForm?.id ? 'Editar proveedor' : 'Nuevo proveedor'" @close="sForm = null">
      <form v-if="sForm" id="sform" class="form-grid" @submit.prevent="saveSupplier">
        <label class="field">Nombre<input v-model="sForm.name" required /></label>
        <label class="field">Contacto<input v-model="sForm.contact" /></label>
        <label class="field">Teléfono<input v-model="sForm.phone" /></label>
        <label class="field">Correo<input v-model="sForm.email" type="email" /></label>
      </form>
      <template #footer>
        <button v-if="sForm?.id" class="btn danger" @click="removeSupplier">Eliminar</button>
        <button class="btn" @click="sForm = null">Cancelar</button>
        <button class="btn primary" form="sform">Guardar</button>
      </template>
    </Modal>

    <Modal :open="!!pForm" title="Registrar compra (entrada de mercancía)" width="760px" @close="pForm = null">
      <form v-if="pForm" id="pform" class="grid" @submit.prevent="savePurchase">
        <div class="form-grid">
          <label class="field">Proveedor<select v-model="pForm.supplier_id"><option :value="null">—</option><option v-for="s in suppliers" :key="s.id" :value="s.id">{{ s.name }}</option></select></label>
          <label class="field">Referencia / factura<input v-model="pForm.reference" /></label>
        </div>
        <div class="table-wrap"><table class="table" style="min-width: 560px">
          <thead><tr><th>Producto</th><th class="num">Cantidad</th><th class="num">Costo unitario</th><th class="num">Subtotal</th><th></th></tr></thead>
          <tbody>
            <tr v-for="(it, i) in pForm.items" :key="i">
              <td>
                <select v-model="it.product_id" required @change="it.cost = products.find((p) => p.id === it.product_id)?.cost || 0">
                  <option :value="null" disabled>Producto…</option>
                  <option v-for="p in products" :key="p.id" :value="p.id">{{ p.name }}{{ unitTag(p) }}</option>
                </select>
              </td>
              <td><input v-model.number="it.quantity" type="number" min="0.001" step="0.001" required :placeholder="`Cantidad${unitTag(productOf(it))}`" :title="`Cantidad${unitTag(productOf(it))}`" /></td>
              <td><input v-model.number="it.cost" type="number" min="0" step="0.000001" required :placeholder="costLabel(it)" :title="costLabel(it)" /></td>
              <td class="num">{{ biz.money(it.quantity * it.cost) }}</td>
              <td><button type="button" class="btn sm danger" @click="pForm.items.splice(i, 1)">✕</button></td>
            </tr>
          </tbody>
        </table></div>
        <div class="row">
          <button type="button" class="btn sm" @click="pForm.items.push({ product_id: null, quantity: 1, cost: 0 })">＋ Agregar producto</button>
          <label class="check"><input v-model="pForm.update_cost" type="checkbox" /> Actualizar costo de los productos</label>
          <span class="spacer" />
          <strong>Total: {{ biz.money(pForm.items.reduce((a, i) => a + i.quantity * i.cost, 0)) }}</strong>
        </div>
      </form>
      <template #footer>
        <button class="btn" @click="pForm = null">Cancelar</button>
        <button class="btn primary" form="pform" :disabled="!pForm?.items.length">Registrar compra</button>
      </template>
    </Modal>
  </div>
</template>

<script setup>
import { onMounted, ref } from 'vue'
import { useBusiness } from '../stores/business'
import { attempt } from '../api'
import Modal from '../components/Modal.vue'

const biz = useBusiness()
const tab = ref('purchases')
const suppliers = ref([])
const purchases = ref([])
const products = ref([])
const sForm = ref(null)
const pForm = ref(null)

const productOf = (it) => products.value.find((p) => p.id === it.product_id)
const unitTag = (p) => (p?.unit && p.unit !== 'u' ? ` (${p.unit})` : '')
const costLabel = (it) => {
  const p = productOf(it)
  return p?.unit && p.unit !== 'u' ? `Costo por ${p.unit}` : 'Costo unitario'
}

async function load() {
  ;[suppliers.value, purchases.value] = await Promise.all([biz.get('suppliers'), biz.get('purchases')])
}
async function newPurchase() {
  if (!products.value.length) products.value = (await biz.get('products')).filter((p) => p.track_stock)
  pForm.value = { supplier_id: null, reference: '', update_cost: true, items: [{ product_id: null, quantity: 1, cost: 0 }] }
}
async function saveSupplier() {
  const f = { ...sForm.value, email: sForm.value.email || null }
  if (await attempt(() => (f.id ? biz.put(`suppliers/${f.id}`, f) : biz.post('suppliers', f)), 'Proveedor guardado')) { sForm.value = null; load() }
}
async function removeSupplier() {
  if (confirm('¿Eliminar proveedor?') && (await attempt(() => biz.del(`suppliers/${sForm.value.id}`)))) { sForm.value = null; load() }
}
async function savePurchase() {
  if (await attempt(() => biz.post('purchases', pForm.value), 'Compra registrada: inventario actualizado')) { pForm.value = null; products.value = []; load() }
}

onMounted(load)
</script>
