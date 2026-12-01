<template>
  <div class="page">
    <div class="page-head">
      <h1>Productos</h1>
      <span class="spacer" />
      <button class="btn" @click="catOpen = true">Categorías</button>
      <button class="btn primary" @click="edit()">＋ Nuevo producto</button>
    </div>
    <div class="card">
      <div class="row filters">
        <input v-model="search" placeholder="Buscar…" style="max-width: 280px" />
        <select v-model="cat" style="max-width: 220px">
          <option :value="null">Todas las categorías</option>
          <option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option>
        </select>
      </div>
      <div class="table-wrap">
        <table class="table">
          <thead><tr>
            <th>Producto</th><th>Categoría</th><th v-if="biz.has('barcode')">Código</th>
            <th class="num">Precio</th><th class="num">Costo</th><th class="num">Margen</th><th class="num">Stock</th><th>Estado</th><th></th>
          </tr></thead>
          <tbody>
            <tr v-for="p in filtered" :key="p.id">
              <td><strong>{{ p.name }}</strong> <span v-if="p.send_to_kitchen && biz.has('kitchen')" title="Se prepara en cocina/barra">🔥</span></td>
              <td><span v-if="p.category" class="dot" :style="{ background: p.category.color }" />{{ p.category?.name || '—' }}</td>
              <td v-if="biz.has('barcode')" class="small">{{ p.barcode || '—' }}</td>
              <td class="num">{{ biz.money(p.price) }}</td>
              <td class="num muted">{{ biz.money(p.cost) }}</td>
              <td class="num">{{ p.price ? Math.round(((p.price - p.cost) / p.price) * 100) : 0 }}%</td>
              <td class="num"><span v-if="p.track_stock" :class="{ low: p.stock <= p.min_stock }">{{ +p.stock }}</span><span v-else class="muted">—</span></td>
              <td><span class="badge" :class="p.active ? 'ok' : ''">{{ p.active ? 'Activo' : 'Inactivo' }}</span></td>
              <td class="num"><button class="btn sm" @click="edit(p)">Editar</button></td>
            </tr>
          </tbody>
        </table>
        <div v-if="!filtered.length" class="empty">Sin productos</div>
      </div>
    </div>

    <Modal :open="!!form" :title="form?.id ? 'Editar producto' : 'Nuevo producto'" @close="form = null">
      <form v-if="form" id="pform" class="form-grid" @submit.prevent="save">
        <label class="field" style="grid-column: 1 / -1">Nombre<input v-model="form.name" required /></label>
        <label class="field">Categoría
          <select v-model="form.category_id"><option :value="null">Sin categoría</option><option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option></select>
        </label>
        <label v-if="biz.has('barcode')" class="field">Código de barras<input v-model="form.barcode" /></label>
        <label class="field">Precio de venta<input v-model.number="form.price" type="number" step="0.01" min="0" required /></label>
        <label class="field">Costo<input v-model.number="form.cost" type="number" step="0.01" min="0" /></label>
        <label v-if="!form.id && form.track_stock" class="field">Stock inicial<input v-model.number="form.stock" type="number" step="0.001" /></label>
        <label v-if="form.track_stock" class="field">Stock mínimo<input v-model.number="form.min_stock" type="number" step="0.001" min="0" /></label>
        <label class="field" style="grid-column: 1 / -1">Descripción (página pública)<textarea v-model="form.description" rows="2" maxlength="1000" placeholder="Ingredientes, tamaño, presentación…" /></label>
        <label class="field" style="grid-column: 1 / -1">Foto (URL de la imagen)<input v-model.trim="form.image_url" placeholder="https://…/foto.jpg" /></label>
        <img v-if="/^https?:\/\//.test(form.image_url || '')" :src="form.image_url" alt="" class="pimg" />
        <label class="check"><input v-model="form.track_stock" type="checkbox" /> Controlar inventario</label>
        <label v-if="biz.has('kitchen')" class="check"><input v-model="form.send_to_kitchen" type="checkbox" /> Enviar a {{ biz.kitchenLabel.toLowerCase() }}</label>
        <label class="check"><input v-model="form.active" type="checkbox" /> Activo (visible en venta y en la página)</label>
      </form>
      <template #footer>
        <button v-if="form?.id" class="btn danger" @click="remove">Eliminar</button>
        <button class="btn" @click="form = null">Cancelar</button>
        <button class="btn primary" form="pform">Guardar</button>
      </template>
    </Modal>

    <Modal :open="catOpen" title="Categorías" @close="catOpen = false">
      <div v-for="c in categories" :key="c.id" class="row catrow">
        <input v-model="c.color" type="color" class="color" @change="saveCat(c)" />
        <input v-model="c.name" @change="saveCat(c)" />
        <span class="small muted">{{ c.products_count }}</span>
        <button class="btn sm danger" @click="removeCat(c)">✕</button>
      </div>
      <form class="row" style="margin-top: .8rem" @submit.prevent="addCat">
        <input v-model="newCat" placeholder="Nueva categoría" required />
        <button class="btn primary">Agregar</button>
      </form>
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
const categories = ref([])
const search = ref('')
const cat = ref(null)
const form = ref(null)
const catOpen = ref(false)
const newCat = ref('')

const filtered = computed(() => {
  const s = search.value.toLowerCase()
  return products.value.filter((p) => (!cat.value || p.category_id === cat.value) && (!s || p.name.toLowerCase().includes(s) || (p.barcode || '').includes(s)))
})

async function load() {
  ;[products.value, categories.value] = await Promise.all([biz.get('products'), biz.get('categories')])
}

function edit(p) {
  form.value = p
    ? { ...p }
    : { name: '', category_id: cat.value, barcode: '', price: 0, cost: 0, stock: 0, min_stock: 0, track_stock: true, send_to_kitchen: false, active: true, description: '', image_url: '' }
}

async function save() {
  const f = { ...form.value, barcode: form.value.barcode || null, image_url: form.value.image_url || null, description: form.value.description || null }
  const r = await attempt(() => (f.id ? biz.put(`products/${f.id}`, f) : biz.post('products', f)), 'Producto guardado')
  if (r) { form.value = null; load() }
}

async function remove() {
  if (!confirm('¿Eliminar producto?')) return
  if (await attempt(() => biz.del(`products/${form.value.id}`), 'Eliminado')) { form.value = null; load() }
}

async function addCat() {
  if (await attempt(() => biz.post('categories', { name: newCat.value, color: '#64748b', position: categories.value.length }))) { newCat.value = ''; load() }
}
const saveCat = (c) => attempt(() => biz.put(`categories/${c.id}`, c))
async function removeCat(c) {
  if (confirm(`¿Eliminar "${c.name}"? Sus productos quedarán sin categoría.`) && (await attempt(() => biz.del(`categories/${c.id}`)))) load()
}

onMounted(load)
</script>

<style scoped>
.filters { margin-bottom: .8rem; }
.dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: .4rem; }
.low { color: var(--danger); font-weight: 700; }
.catrow { margin-bottom: .4rem; flex-wrap: nowrap; }
.pimg { grid-column: 1 / -1; max-height: 140px; border-radius: 8px; object-fit: cover; }
.color { width: 44px; padding: 2px; height: 36px; }
</style>
