<template>
  <div class="page">
    <div class="page-head">
      <h1>Caja</h1>
      <span v-if="s" class="badge ok">Abierta desde {{ fmt(s.opened_at) }}</span>
      <span v-else-if="loaded" class="badge danger">Cerrada</span>
    </div>

    <div v-if="lastDebt" class="diff bad" style="margin-bottom: 1rem">
      Se registró una deuda de <strong>{{ biz.money(lastDebt.amount) }}</strong> al responsable del turno por el faltante del cierre.
      <RouterLink :to="{ name: 'debts' }">Ver deudas</RouterLink>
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
          <h2>Cerrar caja (arqueo)</h2>
          <form class="grid" @submit.prevent="close()">
            <label class="field">Efectivo contado<input v-model.number="closing" type="number" min="0" step="0.01" required /></label>
            <div v-if="closing !== null && closing !== ''" class="diff" :class="diff === 0 ? 'ok' : diff > 0 ? 'info' : 'bad'">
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
            <button class="btn danger solid">Cerrar caja</button>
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
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useBusiness } from '../stores/business'
import api, { attempt } from '../api'
import { toast } from '../composables/toast'
import { PAY_METHODS } from '../modules'
import StatTile from '../components/StatTile.vue'

const biz = useBusiness()
const s = ref(null)
const loaded = ref(false)
const history = ref([])
const opening = ref(0)
const closing = ref(null)
const notes = ref('')
const responsible = ref('')
const members = ref([])
const lastDebt = ref(null)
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
async function close(force = false) {
  if (!confirm(`¿Cerrar la caja con ${biz.money(closing.value)} contados?`)) return
  const body = { closing_amount: closing.value, notes: notes.value, force }
  if (isAdmin.value && responsible.value) body.responsible_user_id = responsible.value
  let res
  try {
    res = await biz.post('cash/close', body)
  } catch (e) {
    const msg = e?.response?.data?.message || ''
    if (msg.includes('órdenes abiertas') && confirm(msg + '\n\n¿Cerrar de todas formas?')) return close(true)
    return attempt(() => Promise.reject(e))
  }
  closing.value = null
  notes.value = ''
  responsible.value = ''
  lastDebt.value = res?.debt || null
  if (lastDebt.value) toast(`Se registró una deuda de ${biz.money(lastDebt.value.amount)} al responsable del turno`, 'info', 6000)
  load()
}

onMounted(() => {
  load()
  if (isAdmin.value) api.get(`/businesses/${biz.slug}/members`).then((r) => { members.value = r.data }).catch(() => {})
})
</script>

<style scoped>
.openbox { max-width: 520px; }
.diff { padding: .6rem; border-radius: 8px; }
.diff.ok { background: #dcfce7; } .diff.info { background: #dbeafe; } .diff.bad { background: #fee2e2; }
</style>
