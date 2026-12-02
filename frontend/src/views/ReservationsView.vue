<template>
  <div class="page">
    <div class="page-head">
      <h1>Reservaciones</h1>
      <span v-if="alertCount" class="badge danger" :title="`${alerts.late.length} retrasada(s), ${alerts.upcoming.length} en la próxima hora`">{{ alertCount }} aviso(s)</span>
      <input v-model="date" type="date" style="max-width: 180px" @change="load" />
      <button class="btn sm" @click="date = ''; load()">Próximas</button>
      <span class="spacer" />
      <button class="btn primary" @click="edit()">＋ Nueva reservación</button>
    </div>
    <div v-if="alertCount" class="alerts">
      <div v-if="alerts.late.length" class="alert late">
        <strong>⏰ Retrasadas ({{ alerts.late.length }})</strong>
        <ul>
          <li v-for="r in alerts.late" :key="r.id">
            {{ r.customer_name }} · {{ hhmm(r.reserved_at) }} · {{ tableName(r.table_id) }} —
            <b>{{ minutesLate(r) }} min tarde</b>; pasa a "No llegó" a las {{ hhmm(r.no_show_at) }}
          </li>
        </ul>
      </div>
      <div v-if="alerts.upcoming.length" class="alert soon">
        <strong>🔔 Llegan en la próxima hora ({{ alerts.upcoming.length }})</strong>
        <ul>
          <li v-for="r in alerts.upcoming" :key="r.id">
            {{ r.customer_name }} · {{ hhmm(r.reserved_at) }} ({{ minutesTo(r) }}) · {{ r.people }} 👤 · {{ tableName(r.table_id) }}
          </li>
        </ul>
      </div>
      <div v-if="alerts.out_of_service.length" class="alert late">
        <strong>🚫 Reservaciones en mesas fuera de servicio ({{ alerts.out_of_service.length }})</strong>
        <ul>
          <li v-for="r in alerts.out_of_service" :key="r.id">
            {{ r.customer_name }} · {{ new Date(r.reserved_at).toLocaleString('es', { dateStyle: 'medium', timeStyle: 'short' }) }} · {{ tableName(r.table_id) }} —
            <a href="#" @click.prevent="edit(list.find((x) => x.id === r.id) || r)">asignar otra mesa</a>
          </li>
        </ul>
      </div>
    </div>

    <div class="card table-wrap">
      <table class="table">
        <thead><tr><th>Fecha y hora</th><th>Cliente</th><th>Teléfono</th><th class="num">Personas</th><th>Mesa</th><th>Estado</th><th></th></tr></thead>
        <tbody>
          <tr v-for="r in list" :key="r.id" :class="{ 'row-late': hold(r) === 'late', 'row-soon': soon(r) }">
            <td>{{ new Date(r.reserved_at).toLocaleString('es', { dateStyle: 'medium', timeStyle: 'short' }) }}</td>
            <td><strong>{{ r.customer_name }}</strong><div v-if="r.notes" class="small muted">{{ r.notes }}</div></td>
            <td>{{ r.phone || '—' }}</td>
            <td class="num">{{ r.people }}</td>
            <td>
              {{ tables.find((t) => t.id === r.table_id)?.name || '—' }}
              <div v-if="outOfService(r.table_id) && canSeat(r)"><span class="badge danger">Fuera de servicio</span></div>
            </td>
            <td>
              <select v-model="r.status" class="status" @change="quick(r)">
                <option v-for="(l, k) in statuses" :key="k" :value="k">{{ l }}</option>
              </select>
              <div v-if="hold(r)" class="hold">
                <span v-if="hold(r) === 'held'" class="badge warn" title="Nadie más puede abrir esta mesa">Mesa retenida</span>
                <span v-else class="badge danger" :title="`Si no llegan antes de ${tolerance} min pasa a «No llegó» y la mesa se libera`">Retrasada</span>
              </div>
            </td>
            <td class="num actions">
              <template v-if="canSeat(r)">
                <span v-if="outOfService(r.table_id)" class="small muted">Mesa fuera de servicio: asigna otra</span>
                <button v-else-if="r.table_id" class="btn sm primary" @click="seat(r)">Sentar</button>
                <span v-else class="small muted">Asigna una mesa para sentarlos</span>
              </template>
              <button class="btn sm" @click="edit(r)">Editar</button>
            </td>
          </tr>
        </tbody>
      </table>
      <div v-if="!list.length" class="empty">Sin reservaciones</div>
    </div>

    <Modal :open="!!form" :title="form?.id ? 'Editar reservación' : 'Nueva reservación'" @close="form = null">
      <form v-if="form" id="rform" class="form-grid" @submit.prevent="save">
        <label class="field">Cliente<input v-model="form.customer_name" required /></label>
        <label class="field">Teléfono<input v-model="form.phone" /></label>
        <label class="field">Fecha y hora<input v-model="form.reserved_at" type="datetime-local" required :disabled="locked" /></label>
        <label class="field">Personas<input v-model.number="form.people" type="number" min="1" /></label>
        <label class="field">Mesa
          <select v-model="form.table_id" :disabled="locked"><option :value="null">Sin asignar</option><option v-for="t in tables" :key="t.id" :value="t.id" :disabled="t.out_of_service && t.id !== form.original_table_id">{{ t.name }} ({{ t.seats }} 👤){{ t.out_of_service ? ' · fuera de servicio' : '' }}</option></select>
        </label>
        <label class="field">Estado<select v-model="form.status"><option v-for="(l, k) in statuses" :key="k" :value="k">{{ l }}</option></select></label>
        <label class="field" style="grid-column: 1 / -1">Notas<textarea v-model="form.notes" rows="2" /></label>
        <p v-if="locked" class="small muted" style="grid-column: 1 / -1; margin: 0">
          Esta reservación ya fue {{ form.status === 'seated' ? 'sentada' : 'completada' }}: la hora y la mesa no se pueden cambiar. El estado sí.
        </p>
        <p class="small muted" style="grid-column: 1 / -1; margin: 0">
          La mesa se reserva desde 45 min antes de la hora. Cada reservación ocupa la mesa 90 minutos; el sistema no deja reservar la misma mesa más cerca que eso.
          Si no se sientan {{ tolerance }} min después de la hora, la reservación pasa sola a «No llegó». Las mesas fuera de servicio no se pueden reservar.
        </p>
      </form>
      <template #footer>
        <button v-if="form?.id" class="btn danger" @click="remove">Eliminar</button>
        <button class="btn" @click="form = null">Cancelar</button>
        <button class="btn primary" form="rform">Guardar</button>
      </template>
    </Modal>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { useBusiness } from '../stores/business'
import { attempt } from '../api'
import Modal from '../components/Modal.vue'

const biz = useBusiness()
const router = useRouter()
const now = ref(Date.now())
let timer = null
const list = ref([])
const tables = ref([])
const date = ref('')
const form = ref(null)
const statuses = { pending: 'Pendiente', confirmed: 'Confirmada', seated: 'Sentados', completed: 'Completada', cancelled: 'Cancelada', no_show: 'No llegó' }
const alerts = ref({ upcoming: [], late: [], out_of_service: [], tolerance: 30, ahead: 60 })
const tolerance = computed(() => alerts.value.tolerance || 30)
const alertCount = computed(() => alerts.value.late.length + alerts.value.upcoming.length + alerts.value.out_of_service.length)

const loadAlerts = async () => { try { alerts.value = await biz.get('reservations/alerts') } catch { /* los avisos no bloquean la pantalla */ } }
const load = async () => {
  const [l] = await Promise.all([biz.get('reservations', date.value ? { date: date.value } : {}), loadAlerts()])
  list.value = l
}
const hhmm = (d) => new Date(d).toLocaleTimeString('es', { hour: '2-digit', minute: '2-digit', hour12: false })
const tableName = (id) => (id ? tables.value.find((t) => t.id === id)?.name || 'Mesa' : 'sin mesa')
const outOfService = (id) => !!id && !!tables.value.find((t) => t.id === id)?.out_of_service
const minutesLate = (r) => Math.max(0, Math.round((now.value - new Date(r.reserved_at).getTime()) / 60000))
function minutesTo(r) {
  const m = Math.round((new Date(r.reserved_at).getTime() - now.value) / 60000)
  return m <= 0 ? 'ahora' : `en ${m} min`
}
// llega en la próxima hora
function soon(r) {
  if (!['pending', 'confirmed'].includes(r.status)) return false
  const m = (new Date(r.reserved_at).getTime() - now.value) / 60000
  return m >= 0 && m <= (alerts.value.ahead || 60)
}
const toLocal = (d) => { const x = new Date(d); x.setMinutes(x.getMinutes() - x.getTimezoneOffset()); return x.toISOString().slice(0, 16) }

const canSeat = (r) => ['pending', 'confirmed'].includes(r.status)
// Estado en vivo frente al reloj: 'held' (mesa retenida) | 'late' (retrasada, mesa liberada) | null
function hold(r) {
  if (!canSeat(r)) return null
  const diff = (now.value - new Date(r.reserved_at).getTime()) / 60000
  if (diff > 0 && diff <= tolerance.value) return 'late'
  if (diff > tolerance.value) return null // ya pasó a «No llegó» (se verá al recargar)
  if (diff >= -45 && r.table_id) return 'held'
  return null
}
const locked = computed(() => !!form.value?.id && ['seated', 'completed'].includes(form.value.original_status))
const seat = (r) => router.push({ name: 'pos', query: { type: 'table', table_id: r.table_id, reservation_id: r.id } })

function edit(r) {
  form.value = r ? { ...r, original_status: r.status, original_table_id: r.table_id, reserved_at: toLocal(r.reserved_at) } : { customer_name: '', phone: '', people: 2, reserved_at: toLocal(Date.now() + 3600e3), table_id: null, status: 'pending', notes: '' }
}
async function save() {
  const f = { ...form.value, reserved_at: new Date(form.value.reserved_at).toISOString() }
  delete f.original_status
  delete f.original_table_id
  if (locked.value) { delete f.reserved_at; delete f.table_id }
  if (await attempt(() => (f.id ? biz.put(`reservations/${f.id}`, f) : biz.post('reservations', f)), 'Reservación guardada')) { form.value = null; load() }
}
const quick = (r) => attempt(() => biz.put(`reservations/${r.id}`, { status: r.status }))
async function remove() {
  if (confirm('¿Eliminar reservación?') && (await attempt(() => biz.del(`reservations/${form.value.id}`)))) { form.value = null; load() }
}

onBeforeUnmount(() => clearInterval(timer))
onMounted(async () => {
  let ticks = 0
  const loadTables = async () => { if (biz.has('tables')) { try { tables.value = await biz.get('tables') } catch { /* se conserva la lista anterior */ } } }
  timer = setInterval(() => {
    now.value = Date.now()
    if (++ticks % 2 === 0) { load(); loadTables() } // cada minuto: estados (No llegó), avisos y mesas fuera de servicio al día
  }, 30000)
  await loadTables(); load()
})
</script>

<style scoped>
.status { padding: .25rem .4rem; font-size: .85rem; max-width: 140px; }
.hold { margin-top: .25rem; }
.alerts { display: grid; gap: .6rem; margin-bottom: 1rem; }
.alert { padding: .6rem .8rem; border-radius: 10px; border: 1px solid; }
.alert ul { margin: .3rem 0 0; padding-left: 1.1rem; }
.alert.late { background: #fef2f2; border-color: #fecaca; color: #991b1b; }
.alert.soon { background: #fffbeb; border-color: #fde68a; color: #92400e; }
tr.row-late td { background: #fef2f2; }
tr.row-soon td { background: #fffbeb; }
.actions { white-space: normal; }
.actions > * { margin-left: .35rem; }
</style>
