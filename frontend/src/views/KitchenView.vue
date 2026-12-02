<template>
  <div class="page kds">
    <div class="page-head">
      <h1>👨‍🍳 {{ biz.kitchenLabel }}</h1>
      <span class="small muted">Se actualiza cada 5 s · {{ tickets.length }} órdenes</span>
      <span class="spacer" />
      <label class="check"><input v-model="sound" type="checkbox" /> Sonido en pedidos nuevos</label>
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
          <div>
            <strong>{{ +it.quantity }}×</strong> {{ it.name }}
            <div v-if="it.notes" class="small notes">{{ it.notes }}</div>
          </div>
          <button class="btn sm" :class="{ primary: it.kitchen_status !== 'ready', ok: it.kitchen_status === 'ready' }" @click="advance(it)">
            {{ next[it.kitchen_status].label }}
          </button>
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { onBeforeUnmount, onMounted, ref } from 'vue'
import { useBusiness } from '../stores/business'
import { attempt } from '../api'
import { ORDER_TYPES } from '../modules'

const biz = useBusiness()
const tickets = ref([])
const sound = ref(false)
const next = {
  pending: { status: 'preparing', label: 'Preparar' },
  preparing: { status: 'ready', label: 'Listo ✔' },
  ready: { status: 'served', label: 'Entregado' },
}
let timer
let known = new Set()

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

onMounted(() => { load(); timer = setInterval(load, 5000) })
onBeforeUnmount(() => clearInterval(timer))
</script>

<style scoped>
.board { display: grid; grid-template-columns: repeat(auto-fill, minmax(min(100%, 270px), 1fr)); gap: .8rem; align-items: start; }
.ticket { border-top: 5px solid var(--accent); }
.ticket.late { border-top-color: var(--danger); }
.head { margin-bottom: .5rem; }
.item { display: flex; justify-content: space-between; align-items: center; gap: .5rem; padding: .5rem 0; border-top: 1px dashed var(--border); }
.item.preparing { background: #eff6ff; margin: 0 -.5rem; padding: .5rem; }
.item.ready { background: #f0fdf4; margin: 0 -.5rem; padding: .5rem; }
.notes { color: var(--warn); }
</style>
