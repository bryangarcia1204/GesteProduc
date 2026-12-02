<template>
  <div class="page">
    <div class="page-head">
      <h1>Productos</h1>
      <span class="spacer" />
      <button class="btn" @click="catOpen = true">Categorías</button>
      <button class="btn primary" @click="edit()">{{ tab === 'ingredients' ? '＋ Nuevo insumo' : '＋ Nuevo producto' }}</button>
    </div>
    <div class="card">
      <div v-if="biz.has('kitchen')" class="tabs" style="margin-bottom: .8rem">
        <button class="tab" :class="{ active: tab === 'products' }" @click="tab = 'products'">Productos</button>
        <button class="tab" :class="{ active: tab === 'ingredients' }" @click="tab = 'ingredients'">Insumos ({{ ingredientsList.length }})</button>
      </div>
      <p v-if="tab === 'ingredients'" class="small muted" style="margin: 0 0 .8rem">Los insumos son ingredientes: se compran y se cuentan, pero no se venden. Se descuentan del inventario al marchar una orden, según la receta del producto.</p>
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
            <th v-if="tab !== 'ingredients'" class="num">Precio</th><th v-if="seesCosts" class="num">{{ tab === 'ingredients' ? 'Costo por unidad' : 'Costo' }}</th><th v-if="seesCosts && tab !== 'ingredients'" class="num">Margen</th><th class="num">Stock</th><th>Estado</th><th></th>
          </tr></thead>
          <tbody>
            <tr v-for="p in filtered" :key="p.id">
              <td><strong>{{ p.name }}</strong> <span v-if="p.is_ingredient" class="badge">Insumo</span> <span v-if="p.send_to_kitchen && biz.has('kitchen')" title="Se prepara en cocina/barra">🔥</span></td>
              <td><span v-if="p.category" class="dot" :style="{ background: p.category.color }" />{{ p.category?.name || '—' }}</td>
              <td v-if="biz.has('barcode')" class="small">{{ p.barcode || '—' }}</td>
              <td v-if="tab !== 'ingredients'" class="num">{{ biz.money(p.price) }}</td>
              <td v-if="seesCosts" class="num muted">
                {{ biz.unitCost(p.cost) }}<span v-if="p.is_ingredient" class="small"> / {{ p.unit || 'u' }}</span>
                <div v-if="p.recipe_cost != null" class="small rcost">
                  <span v-if="p.cost_from_recipe" class="badge ok" title="El costo se actualiza solo cuando cambian la receta o el costo de sus insumos">↻ De la receta</span>
                  <template v-else>
                    Receta: {{ biz.unitCost(p.recipe_cost) }}
                    <button v-if="Math.abs(p.recipe_cost - (p.cost || 0)) > 0.0000005" class="btn sm" title="Guardar el costo estimado de la receta como costo del producto" @click="useRecipeCost(p)">Usar este costo</button>
                  </template>
                </div>
              </td>
              <td v-if="seesCosts && tab !== 'ingredients'" class="num">{{ p.price ? Math.round(((p.price - (p.cost || 0)) / p.price) * 100) : 0 }}%</td>
              <td class="num"><span v-if="p.track_stock" :class="{ low: p.stock <= p.min_stock }">{{ +p.stock }}<span v-if="p.is_ingredient"> {{ p.unit || 'u' }}</span></span><span v-else class="muted">—</span></td>
              <td><span class="badge" :class="p.active ? 'ok' : ''">{{ p.active ? 'Activo' : 'Inactivo' }}</span></td>
              <td class="num">
                <button v-if="canRecipes && p.send_to_kitchen && !p.is_ingredient" class="btn sm" @click="openRecipe(p)">Receta<span v-if="recipesByProduct[p.id]?.length" class="badge ok" style="margin-left: .3rem">✔</span></button>
                <button class="btn sm" @click="edit(p)">Editar</button>
              </td>
            </tr>
          </tbody>
        </table>
        <div v-if="!filtered.length" class="empty">{{ tab === 'ingredients' ? 'Sin insumos' : 'Sin productos' }}</div>
      </div>
    </div>

    <Modal :open="!!form" :title="form?.id ? 'Editar producto' : 'Nuevo producto'" @close="form = null">
      <form v-if="form" id="pform" class="form-grid" @submit.prevent="save">
        <label class="field" style="grid-column: 1 / -1">Nombre<input v-model="form.name" required /></label>
        <label class="field">Categoría
          <select v-model="form.category_id"><option :value="null">Sin categoría</option><option v-for="c in categories" :key="c.id" :value="c.id">{{ c.name }}</option></select>
        </label>
        <label v-if="biz.has('barcode')" class="field">Código de barras<input v-model="form.barcode" /></label>
        <label v-if="biz.has('kitchen')" class="check" style="grid-column: 1 / -1">
          <input v-model="form.is_ingredient" type="checkbox" @change="onIngredient" /> Es un insumo (ingrediente: se compra y se cuenta, no se vende)
        </label>
        <label v-if="form.is_ingredient" class="field">Unidad de medida
          <select v-model="form.unit"><option v-for="u in UNITS" :key="u[0]" :value="u[0]">{{ u[1] }} ({{ u[0] }})</option></select>
        </label>
        <label v-if="!form.is_ingredient" class="field">Precio de venta<input v-model.number="form.price" type="number" step="0.01" min="0" required /></label>
        <label class="field">{{ form.is_ingredient ? `Costo por ${unitName(form.unit)}` : 'Costo' }}<input v-model.number="form.cost" type="number" step="0.000001" min="0" :disabled="!!form.cost_from_recipe" /></label>
        <label v-if="!form.is_ingredient && form.id && recipesByProduct[form.id]?.length" class="check" style="grid-column: 1 / -1">
          <input v-model="form.cost_from_recipe" type="checkbox" /> Costo desde la receta (se actualiza solo cuando cambian la receta o el costo de sus insumos)
        </label>
        <p v-if="form.is_ingredient" class="small muted" style="grid-column: 1 / -1; margin: 0">El costo y el stock son por unidad de medida ({{ form.unit }}). Las recetas pueden usar otra unidad del mismo tipo (por ejemplo gramos de un insumo que se compra por kilo). El precio de venta no aplica a un insumo.</p>
        <p v-if="form.is_ingredient && form.id && form._unit && form.unit !== form._unit" class="small" style="grid-column: 1 / -1; margin: 0">
          <template v-if="sameFamily(form._unit, form.unit)">Al guardar, el stock, el mínimo y el costo se convierten de {{ form._unit }} a {{ form.unit }} (si no cambias el costo, se recalcula solo). Las recetas conservan su unidad.</template>
          <template v-else>Cambiar de {{ form._unit }} a {{ form.unit }} no convierte nada; si el insumo ya se usa en recetas o consumos solo puede cambiar a una unidad del mismo tipo.</template>
        </p>
        <label v-if="!form.id && form.track_stock" class="field">Stock inicial<input v-model.number="form.stock" type="number" step="0.001" /></label>
        <label v-if="form.track_stock" class="field">Stock mínimo<input v-model.number="form.min_stock" type="number" step="0.001" min="0" /></label>
        <label class="field" style="grid-column: 1 / -1">Descripción (página pública)<textarea v-model="form.description" rows="2" maxlength="1000" placeholder="Ingredientes, tamaño, presentación…" /></label>
        <label class="field" style="grid-column: 1 / -1">Foto (URL de la imagen)<input v-model.trim="form.image_url" placeholder="https://…/foto.jpg" /></label>
        <img v-if="/^https?:\/\//.test(form.image_url || '')" :src="form.image_url" alt="" class="pimg" />
        <label class="check"><input v-model="form.track_stock" type="checkbox" :disabled="form.is_ingredient" /> Controlar inventario</label>
        <label v-if="biz.has('kitchen') && !form.is_ingredient" class="check"><input v-model="form.send_to_kitchen" type="checkbox" /> Enviar a {{ biz.kitchenLabel.toLowerCase() }}</label>
        <label class="check"><input v-model="form.active" type="checkbox" /> Activo (visible en venta y en la página)</label>
      </form>
      <template #footer>
        <button v-if="form?.id" class="btn danger" @click="remove">Eliminar</button>
        <button class="btn" @click="form = null">Cancelar</button>
        <button class="btn primary" form="pform">Guardar</button>
      </template>
    </Modal>

    <Modal :open="!!rp" :title="rp ? `Receta: ${rp.product.name}` : ''" @close="rp = null">
      <div v-if="rp">
        <div v-if="!ingredientsList.length" class="empty">Aún no hay insumos. Crea primero los insumos en la pestaña «Insumos».</div>
        <template v-else>
          <div class="tabs" style="margin-bottom: .8rem">
            <button v-for="(d, i) in rp.drafts" :key="d.key" type="button" class="tab" :class="{ active: rp.sel === i }" @click="rp.sel = i">
              {{ d.is_default ? '★ ' : '' }}{{ d.name || (d.id ? 'Receta' : 'Nueva') }}<span v-if="d.is_default" class="small"> · Base</span>
            </button>
            <button type="button" class="tab" @click="addDraft">＋ Variación</button>
          </div>
          <div v-if="cur" class="form-grid">
            <label class="field">Nombre<input v-model="cur.name" :placeholder="cur.is_default ? 'Receta base' : 'Ej. Con leche de avena'" maxlength="80" /></label>
            <label class="field">Tiempo de preparación (minutos)<input v-model.number="cur.prep_minutes" type="number" min="1" max="1440" step="1" placeholder="Opcional" /></label>
            <p class="small muted" style="grid-column: 1 / -1; margin: 0">El tiempo avisa al elaborador cuando se cumple; no pasa a listo solo.</p>
            <label class="field" style="grid-column: 1 / -1">Notas<textarea v-model="cur.notes" rows="2" placeholder="Pasos, porciones…" /></label>
            <div style="grid-column: 1 / -1">
              <strong>Ingredientes (por unidad elaborada)</strong>
              <div v-for="(it, i) in cur.items" :key="i" class="row ingrow">
                <select v-model="it.ingredient_id" class="ingsel" @change="it.unit = ingUnit(it.ingredient_id) || 'u'">
                  <option :value="null" disabled>Insumo…</option>
                  <option v-for="g in ingredientsList" :key="g.id" :value="g.id" :disabled="usedElsewhere(it, g.id)">{{ g.name }} ({{ g.unit || 'u' }})</option>
                </select>
                <input v-model.number="it.quantity" type="number" min="0.001" step="0.001" class="ingqty" placeholder="Cant." />
                <select v-model="it.unit" class="ingunit" :disabled="!it.ingredient_id" title="Unidad de la receta (se convierte a la del insumo)">
                  <option v-for="u in unitsFor(it.ingredient_id)" :key="u" :value="u">{{ u }}</option>
                </select>
                <span class="small muted lcost">{{ it.ingredient_id ? biz.unitCost(lineCost(it)) : '' }}</span>
                <button type="button" class="btn sm danger" @click="cur.items.splice(i, 1)">✕</button>
              </div>
              <button type="button" class="btn sm" style="margin-top: .5rem" @click="cur.items.push({ ingredient_id: null, quantity: 1, unit: null })">＋ Ingrediente</button>
            </div>
            <div class="small" style="grid-column: 1 / -1">
              Costo estimado por unidad: <strong>{{ biz.unitCost(curCost) }}</strong>
              · Precio de venta: <strong>{{ biz.money(rp.product.price) }}</strong>
              <span v-if="rp.product.price"> · Margen: <strong :class="{ low: curCost > rp.product.price }">{{ Math.round(((rp.product.price - curCost) / rp.product.price) * 100) }}%</strong></span>
            </div>
            <div v-if="cur.is_default && cur.id && rpProduct" class="small row" style="grid-column: 1 / -1; gap: .5rem">
              <span>Costo guardado del producto: <strong>{{ biz.unitCost(rpProduct.cost) }}</strong></span>
              <span v-if="rpProduct.cost_from_recipe" class="badge ok">↻ Se actualiza con la receta</span>
              <button v-else type="button" class="btn sm" title="Guarda el costo de la receta base (ya guardada) como costo del producto" @click="useRecipeCost(rpProduct)">Usar este costo</button>
              <label class="check"><input type="checkbox" :checked="!!rpProduct.cost_from_recipe" @change="useRecipeCost(rpProduct, $event.target.checked)" /> Mantener sincronizado</label>
            </div>
          </div>
        </template>
      </div>
      <template #footer>
        <button v-if="cur && (cur.id || rp.drafts.length > 1)" class="btn danger" @click="removeRecipe">Eliminar receta</button>
        <button v-if="cur?.id && !cur.is_default" class="btn" @click="makeDefault">Marcar como base</button>
        <button class="btn" @click="rp = null">Cerrar</button>
        <button v-if="cur" class="btn primary" @click="saveRecipe">Guardar receta</button>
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
import { toast } from '../composables/toast'
import Modal from '../components/Modal.vue'

const biz = useBusiness()
const UNITS = [['u', 'Unidad'], ['g', 'Gramo'], ['kg', 'Kilogramo'], ['lb', 'Libra'], ['oz', 'Onza'], ['ml', 'Mililitro'], ['l', 'Litro'], ['cda', 'Cucharada'], ['cdta', 'Cucharadita'], ['taza', 'Taza']]
const unitName = (u) => (UNITS.find((x) => x[0] === u)?.[1] || 'unidad').toLowerCase()
const tab = ref('products')
const recipes = ref([])
const rp = ref(null)
let draftKey = 0
const canRecipes = computed(() => biz.has('kitchen') && biz.can('owner', 'admin'))
// the API only sends costs to owner / admin
const seesCosts = computed(() => biz.can('owner', 'admin'))
// unit families and their factor to the base unit (g, ml, u): a recipe line converts to its ingredient's unit
const UNIT_INFO = { u: ['count', 1], g: ['mass', 1], kg: ['mass', 1000], lb: ['mass', 453.59237], oz: ['mass', 28.349523125], ml: ['volume', 1], l: ['volume', 1000], cda: ['volume', 15], cdta: ['volume', 5], taza: ['volume', 240] }
const sameFamily = (a, b) => !!UNIT_INFO[a] && UNIT_INFO[a][0] === UNIT_INFO[b]?.[0]
const unitFactor = (from, to) => (sameFamily(from, to) ? UNIT_INFO[from][1] / UNIT_INFO[to][1] : 1)
const products = ref([])
const categories = ref([])
const search = ref('')
const cat = ref(null)
const form = ref(null)
const catOpen = ref(false)
const newCat = ref('')

const ingredientsList = computed(() => products.value.filter((p) => p.is_ingredient))
const recipesByProduct = computed(() => {
  const m = {}
  for (const r of recipes.value) (m[r.product_id] ||= []).push(r)
  return m
})

const filtered = computed(() => {
  const s = search.value.toLowerCase()
  const ing = tab.value === 'ingredients' && biz.has('kitchen')
  return products.value.filter((p) => !!p.is_ingredient === ing && (!cat.value || p.category_id === cat.value) && (!s || p.name.toLowerCase().includes(s) || (p.barcode || '').includes(s)))
})

async function load() {
  ;[products.value, categories.value] = await Promise.all([biz.get('products'), biz.get('categories')])
  if (canRecipes.value) await loadRecipes()
}
const loadProducts = async () => { products.value = await biz.get('products') }

/** "Usar este costo": the default recipe's cost becomes the product's; sync keeps it following the recipe. */
async function useRecipeCost(p, sync = false) {
  if (await attempt(() => biz.post(`products/${p.id}/recipe-cost`, { sync }), sync ? 'El costo seguirá a la receta' : 'Costo actualizado')) await loadProducts()
}

async function loadRecipes() {
  recipes.value = (await attempt(() => biz.get('recipes'))) || []
}

function onIngredient() {
  const f = form.value
  if (f.is_ingredient) { f.track_stock = true; f.send_to_kitchen = false; f.unit ||= 'u' }
}

function edit(p) {
  form.value = p
    ? { ...p, is_ingredient: !!p.is_ingredient, unit: p.unit || 'u', _unit: p.unit || 'u', cost_from_recipe: !!p.cost_from_recipe }
    : { name: '', category_id: cat.value, barcode: '', price: 0, cost: 0, stock: 0, min_stock: 0, track_stock: true, send_to_kitchen: false, active: true, description: '', image_url: '', is_ingredient: tab.value === 'ingredients' && biz.has('kitchen'), unit: 'u' }
}

async function save() {
  const f = { ...form.value, is_ingredient: !!form.value.is_ingredient, cost_from_recipe: !!form.value.cost_from_recipe, unit: form.value.unit || 'u', barcode: form.value.barcode || null, image_url: form.value.image_url || null, description: form.value.description || null }
  if (f.is_ingredient) { f.track_stock = true; f.send_to_kitchen = false; f.price = Number(f.price) || 0 }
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

// ---- Recetas ----
const cur = computed(() => rp.value?.drafts[rp.value.sel] || null)
const mkDraft = (r) => ({
  key: ++draftKey,
  id: r?.id ?? null,
  name: r?.name || '',
  is_default: !!r?.is_default,
  prep_minutes: r?.prep_minutes ?? null,
  notes: r?.notes || '',
  items: (r?.items || []).map((i) => ({ ingredient_id: i.ingredient_id, quantity: +i.quantity, unit: i.unit || i.ingredient_unit || null })),
})
function openRecipe(p) {
  const list = (recipesByProduct.value[p.id] || []).map(mkDraft)
  if (!list.length) list.push({ ...mkDraft(), is_default: true, items: [{ ingredient_id: null, quantity: 1, unit: null }] })
  rp.value = { product: p, drafts: list, sel: Math.max(0, list.findIndex((d) => d.is_default)) }
}
function addDraft() {
  rp.value.drafts.push({ ...mkDraft(), items: [{ ingredient_id: null, quantity: 1, unit: null }] })
  rp.value.sel = rp.value.drafts.length - 1
}
const ingById = (id) => ingredientsList.value.find((g) => g.id === id)
const ingUnit = (id) => ingById(id)?.unit || ''
const usedElsewhere = (it, id) => cur.value.items.some((o) => o !== it && o.ingredient_id === id)
const unitsFor = (id) => {
  const u = ingUnit(id) || 'u'
  return Object.keys(UNIT_INFO).filter((k) => sameFamily(k, u))
}
// cost of a recipe line: its quantity converted to the ingredient's unit × the ingredient's cost
const lineCost = (it) => {
  const g = ingById(it.ingredient_id)
  if (!g) return 0
  return (Number(it.quantity) || 0) * unitFactor(it.unit || g.unit || 'u', g.unit || 'u') * Number(g.cost || 0)
}
const curCost = computed(() => (cur.value?.items || []).reduce((t, i) => t + lineCost(i), 0))
const rpProduct = computed(() => (rp.value ? products.value.find((p) => p.id === rp.value.product.id) || rp.value.product : null))

// Recarga las recetas y reconstruye las pestañas del modal, seleccionando `selectId`.
async function refreshRecipeModal(selectId, savedKey = null) {
  await Promise.all([loadRecipes(), loadProducts()]) // a product may follow its recipe's cost
  if (!rp.value) return
  // keep the edits of the other tabs: only the one that was just saved takes the server's data
  const prev = rp.value.drafts
  const server = (recipesByProduct.value[rp.value.product.id] || []).map(mkDraft)
  const list = server.map((sd) => {
    const old = prev.find((p) => p.id === sd.id && p.key !== savedKey)
    if (old) { old.is_default = sd.is_default; return old }
    return sd
  }).concat(prev.filter((p) => p.id == null && p.key !== savedKey))
  if (!list.length) list.push({ ...mkDraft(), is_default: true, items: [{ ingredient_id: null, quantity: 1, unit: null }] })
  const i = list.findIndex((d) => d.id === selectId)
  rp.value.drafts = list
  rp.value.sel = i >= 0 ? i : Math.max(0, list.findIndex((d) => d.is_default))
}

async function saveRecipe() {
  const d = cur.value
  const items = d.items.filter((i) => i.ingredient_id)
  if (!items.length) return toast('Agrega al menos un ingrediente', 'error')
  const body = {
    name: d.name || null,
    prep_minutes: d.prep_minutes === '' || d.prep_minutes == null ? null : d.prep_minutes,
    notes: d.notes || null,
    items: items.map((i) => ({ ingredient_id: i.ingredient_id, quantity: Number(i.quantity) || 0, unit: i.unit || null })),
  }
  const r = await attempt(() => (d.id ? biz.put(`recipes/${d.id}`, body) : biz.post('recipes', { ...body, product_id: rp.value.product.id })), 'Receta guardada')
  if (r) await refreshRecipeModal(d.id ?? r.id, d.key)
}
async function makeDefault() {
  const id = cur.value.id
  if (await attempt(() => biz.put(`recipes/${id}`, { is_default: true }), 'Receta base actualizada')) await refreshRecipeModal(id)
}
async function removeRecipe() {
  const d = cur.value
  if (!d.id) { // borrador sin guardar
    rp.value.drafts.splice(rp.value.sel, 1)
    rp.value.sel = 0
    return
  }
  if (!confirm('¿Eliminar esta receta?')) return
  if (await attempt(() => biz.del(`recipes/${d.id}`), 'Receta eliminada')) await refreshRecipeModal(null)
}

onMounted(load)
</script>

<style scoped>
.filters { margin-bottom: .8rem; }
.dot { display: inline-block; width: 10px; height: 10px; border-radius: 50%; margin-right: .4rem; }
.low { color: var(--danger); font-weight: 700; }
.catrow { margin-bottom: .4rem; flex-wrap: nowrap; }
.pimg { grid-column: 1 / -1; max-height: 140px; border-radius: 8px; object-fit: cover; }
.ingrow { margin-top: .4rem; flex-wrap: nowrap; }
.ingsel { flex: 1 1 0; min-width: 0; }
.ingqty { width: 90px; flex: none; }
.ingunit { width: 4.5rem; flex: none; }
.lcost { width: 5.5rem; flex: none; text-align: right; }
.rcost { margin-top: .2rem; }
.color { width: 44px; padding: 2px; height: 36px; }
</style>
