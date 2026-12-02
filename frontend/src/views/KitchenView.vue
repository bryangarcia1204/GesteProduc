<template>
  <div class="page kds">
    <div class="page-head">
      <h1>👨‍🍳 {{ biz.kitchenLabel }}</h1>
      <span class="small muted">Se actualiza cada 5 s · {{ tickets.length }} órdenes</span>
      <span class="spacer" />
      <label class="check"><input v-model="sound" type="checkbox" /> Sonido (pedidos nuevos y tiempo cumplido)</label>
    </div>
    <div v-if="!tickets.length" class="card empty">Sin pedidos pendientes 🎉</div>
    <div class="board">
      <div v-for="t in tickets" :key="t.order.id" class="card ticket" :class="{ late: minutes(t.order.created_at) >= 15 }">
        <div class="row head">
          <strong>#{{ t.order.code }}</strong>
          <span class="badge">{{ t.order.table?.name || t.order.tab_name || ORDER_TYPES[t.order.type] }}</span>
          <span class="spacer" />
          <span class="small">{{ minutes(t.order.created_at) }} min</span>
        </div>
        <div v-if="t.order.notes" class="small notes">📝 {{ t.order.notes }}</div>
        <div v-for="it in t.items" :key="it.id" class="item" :class="it.kitchen_status">
          <div class="item-main">
            <div class="item-info">
              <strong>{{ +it.quantity }}×</strong> {{ it.name }}
              <div v-if="it.notes" class="small notes">{{ it.notes }}</div>
              <div v-if="recipeName(it)" class="small muted wrap">Receta: {{ recipeName(it) }}</div>
              <div v-if="it.consumed?.length" class="small muted wrap">
                {{ it.consumed.map((c) => `${c.name} ${+c.quantity} ${c.unit}`).join(' · ') }}
                <span v-if="lowConsumed(it).length" class="warn-text" :title="'Stock bajo cero: ' + lowConsumed(it).join(', ')">⚠</span>
              </div>
              <div v-if="it.kitchen_status === 'pending' && it.prep_minutes" class="small muted">⏱ {{ it.prep_minutes }} min</div>
              <template v-if="it.kitchen_status === 'preparing' && it.prep_minutes && it.prep_started_at">
                <div v-if="remaining(it) > 0" class="small timer">⏱ {{ clock(remaining(it)) }}</div>
                <div v-else class="small timer-up">⏰ Tiempo cumplido — márcalo como listo</div>
              </template>
            </div>
            <button class="btn sm" :class="{ primary: it.kitchen_status !== 'ready', ok: it.kitchen_status === 'ready' }" @click="advance(it)">
              {{ next[it.kitchen_status].label }}
            </button>
          </div>
          <label v-if="canSwap(it)" class="small variation">Variación
            <select :value="it.recipe_id" @change="askSwap(it, $event)">
              <option v-for="o in it.recipe_options" :key="o.id" :value="o.id">{{ optionLabel(o, it) }}</option>
            </select>
          </label>
        </div>
      </div>
    </div>

    <Modal :open="!!swapping.item" title="Cambiar variación" width="440px" @close="swapping.item = null">
      <form v-if="swapping.item" @submit.prevent="confirmSwap">
        <p class="small">
          {{ +swapping.item.quantity }}× <strong>{{ swapping.item.name }}</strong>:
          {{ recipeName(swapping.item) || 'receta actual' }} → <strong>{{ swapping.item.recipe_options.find((o) => o.id === swapping.recipeId)?.name }}</strong>
        </p>
        <label class="field">Motivo del cambio (obligatorio)
          <input v-model="swapping.reason" required maxlength="190" placeholder="Ej.: se acabó la leche, lo pidió el cliente…" />
        </label>
        <div class="row" style="margin-top: .8rem">
          <span class="spacer" />
          <button type="button" class="btn" @click="swapping.item = null">Cancelar</button>
          <button class="btn primary" :disabled="!swapping.reason.trim()">Cambiar variación</button>
        </div>
      </form>
    </Modal>
  </div>
</template>

<script setup>
import { onBeforeUnmount, onMounted, reactive, ref } from 'vue'
import { useBusiness } from '../stores/business'
import { attempt } from '../api'
import { ORDER_TYPES } from '../modules'
import Modal from '../components/Modal.vue'

const biz = useBusiness()
const tickets = ref([])
const sound = ref(false)
const next = {
  pending: { status: 'preparing', label: 'Preparar' },
  preparing: { status: 'ready', label: 'Listo ✔' },
  ready: { status: 'served', label: 'Entregado' },
}
let timer
let ticker
let known = new Set()
const beeped = new Set()
const now = ref(Date.now())

const minutes = (d) => Math.max(0, Math.round((Date.now() - new Date(d)) / 60000))

function beep() {
  try {
    const ctx = new AudioContext()
    const o = ctx.createOscillator()
    o.connect(ctx.destination)
    o.frequency.value = 880
    o.start()
    o.stop(ctx.currentTime + 0.2)
  } catch { /* ignore */ }
}

const recipeOf = (it) => it.recipe_options?.find((o) => o.id === it.recipe_id)
const recipeName = (it) => recipeOf(it)?.name || null
const canSwap = (it) => biz.can('owner', 'admin', 'cocina') && (it.recipe_options?.length || 0) > 1 && ['pending', 'preparing'].includes(it.kitchen_status)
const lowConsumed = (it) => {
  const opt = recipeOf(it)
  return (it.consumed || []).filter((c) => {
    const l = opt?.lines.find((x) => x.ingredient_id === c.ingredient_id)
    return l && Number(l.stock) < 0
  }).map((c) => c.name)
}
function optionLabel(o, it) {
  // the current recipe's ingredients are already deducted from the stock: only the alternatives need the check
  const short = o.id === it.recipe_id ? [] : o.lines.filter((l) => Number(l.stock) < Number(l.needed)).map((l) => l.name)
  return `${o.name}${o.is_default ? ' (por defecto)' : ''}${short.length ? ` ⚠ falta ${short.join(', ')}` : ''}`
}
// a variation change is audited: the preparer must say why
const swapping = reactive({ item: null, recipeId: null, reason: '' })
function askSwap(it, event) {
  const recipeId = +event.target.value
  event.target.value = it.recipe_id // the select only changes once the change is confirmed
  if (recipeId === it.recipe_id) return
  Object.assign(swapping, { item: it, recipeId, reason: '' })
}
async function confirmSwap() {
  const it = swapping.item
  const r = await attempt(() => biz.put(`kitchen/items/${it.id}/recipe`, { recipe_id: swapping.recipeId, reason: swapping.reason.trim() }), 'Variación cambiada')
  if (r) swapping.item = null
  load()
  return r
}

const remaining = (it) => Math.ceil((new Date(it.prep_started_at).getTime() + it.prep_minutes * 60000 - now.value) / 1000)
const clock = (sec) => `${String(Math.floor(sec / 60)).padStart(2, '0')}:${String(sec % 60).padStart(2, '0')}`

function tick() {
  now.value = Date.now()
  if (!sound.value) return
  for (const t of tickets.value) {
    for (const it of t.items) {
      if (it.kitchen_status === 'preparing' && it.prep_minutes && it.prep_started_at && remaining(it) <= 0 && !beeped.has(it.id)) {
        beeped.add(it.id)
        beep()
      }
    }
  }
}

async function load() {
  const data = await biz.get('kitchen')
  const ids = new Set(data.flatMap((t) => t.items.map((i) => i.id)))
  if (sound.value && [...ids].some((id) => !known.has(id)) && known.size) beep()
  known = ids
  tickets.value = data
}

async function advance(it) {
  const n = next[it.kitchen_status]
  const r = await attempt(() => biz.put(`kitchen/items/${it.id}`, { kitchen_status: n.status }))
  if (r) load()
}

onMounted(() => { load(); timer = setInterval(load, 5000); ticker = setInterval(tick, 1000) })
onBeforeUnmount(() => { clearInterval(timer); clearInterval(ticker) })
</script>

<style scoped>
.board { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 270px), 1fr)); gap: .8rem; align-items: start; }
.ticket { border-top: 5px solid var(--accent); }
.ticket.late { border-top-color: var(--danger); }
.head { margin-bottom: .5rem; }
.item { display: flex; flex-direction: column; gap: .35rem; padding: .5rem 0; border-top: 1px dashed var(--border); min-width: 0; }
.item-main { display: flex; justify-content: space-between; align-items: center; gap: .5rem; min-width: 0; }
.item-info { min-width: 0; overflow-wrap: anywhere; }
.wrap { overflow-wrap: anywhere; }
.variation { display: flex; flex-direction: column; gap: .15rem; min-width: 0; }
.variation select { width: 100%; max-width: 100%; min-width: 0; }
.warn-text { color: var(--warn); }
.timer { color: var(--accent); font-weight: 600; font-variant-numeric: tabular-nums; }
.timer-up { color: #fff; background: var(--danger); font-weight: 700; padding: .25rem .4rem; border-radius: 6px; animation: pulse 1s ease-in-out infinite; overflow-wrap: anywhere; }
@keyframes pulse { 0%, 100% { opacity: 1; } 50% { opacity: .55; } }
.item.preparing { background: #eff6ff; margin: 0 -.5rem; padding: .5rem; }
.item.ready { background: #f0fdf4; margin: 0 -.5rem; padding: .5rem; }
.notes { color: var(--warn); }
</style>
