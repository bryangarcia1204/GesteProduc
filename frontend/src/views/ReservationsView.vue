<template>
  <div class="page">
    <div class="page-head">
      <h1>Reservaciones</h1>
      <input v-model="date" type="date" style="max-width: 180px" @change="load" />
      <button class="btn sm" @click="date = ''; load()">Próximas</button>
      <span class="spacer" />
      <button class="btn primary" @click="edit()">＋ Nueva reservación</button>
    </div>
    <div class="card table-wrap">
      <table class="table">
        <thead><tr><th>Fecha y hora</th><th>Cliente</th><th>Teléfono</th><th class="num">Personas</th><th>Mesa</th><th>Estado</th><th></th></tr></thead>
        <tbody>
          <tr v-for="r in list" :key="r.id">
            <td>{{ new Date(r.reserved_at).toLocaleString('es', { dateStyle: 'medium', timeStyle: 'short' }) }}</td>
            <td><strong>{{ r.customer_name }}</strong><div v-if="r.notes" class="small muted">{{ r.notes }}</div></td>
            <td>{{ r.phone || '—' }}</td>
            <td class="num">{{ r.people }}</td>
            <td>{{ tables.find((t) => t.id === r.table_id)?.name || '—' }}</td>
            <td>
              <select v-model="r.status" class="status" @change="quick(r)">
                <option v-for="(l, k) in statuses" :key="k" :value="k">{{ l }}</option>
              </select>
            </td>
            <td class="num"><button class="btn sm" @click="edit(r)">Editar</button></td>
          </tr>
        </tbody>
      </table>
      <div v-if="!list.length" class="empty">Sin reservaciones</div>
    </div>

    <Modal :open="!!form" :title="form?.id ? 'Editar reservación' : 'Nueva reservación'" @close="form = null">
      <form v-if="form" id="rform" class="form-grid" @submit.prevent="save">
        <label class="field">Cliente<input v-model="form.customer_name" required /></label>
        <label class="field">Teléfono<input v-model="form.phone" /></label>
        <label class="field">Fecha y hora<input v-model="form.reserved_at" type="datetime-local" required /></label>
        <label class="field">Personas<input v-model.number="form.people" type="number" min="1" /></label>
        <label class="field">Mesa
          <select v-model="form.table_id"><option :value="null">Sin asignar</option><option v-for="t in tables" :key="t.id" :value="t.id">{{ t.name }} ({{ t.seats }} 👤)</option></select>
        </label>
        <label class="field">Estado<select v-model="form.status"><option v-for="(l, k) in statuses" :key="k" :value="k">{{ l }}</option></select></label>
        <label class="field" style="grid-column: 1 / -1">Notas<textarea v-model="form.notes" rows="2" /></label>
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
import { onMounted, ref } from 'vue'
import { useBusiness } from '../stores/business'
import { attempt } from '../api'
import Modal from '../components/Modal.vue'

const biz = useBusiness()
const list = ref([])
const tables = ref([])
const date = ref('')
const form = ref(null)
const statuses = { pending: 'Pendiente', confirmed: 'Confirmada', seated: 'Sentados', cancelled: 'Cancelada', no_show: 'No asistió' }

const load = async () => { list.value = await biz.get('reservations', date.value ? { date: date.value } : {}) }
const toLocal = (d) => { const x = new Date(d); x.setMinutes(x.getMinutes() - x.getTimezoneOffset()); return x.toISOString().slice(0, 16) }

function edit(r) {
  form.value = r ? { ...r, reserved_at: toLocal(r.reserved_at) } : { customer_name: '', phone: '', people: 2, reserved_at: toLocal(Date.now() + 3600e3), table_id: null, status: 'pending', notes: '' }
}
async function save() {
  const f = { ...form.value, reserved_at: new Date(form.value.reserved_at).toISOString() }
  if (await attempt(() => (f.id ? biz.put(`reservations/${f.id}`, f) : biz.post('reservations', f)), 'Reservación guardada')) { form.value = null; load() }
}
const quick = (r) => attempt(() => biz.put(`reservations/${r.id}`, { status: r.status }))
async function remove() {
  if (confirm('¿Eliminar reservación?') && (await attempt(() => biz.del(`reservations/${form.value.id}`)))) { form.value = null; load() }
}

onMounted(async () => { tables.value = biz.has('tables') ? await biz.get('tables') : []; load() })
</script>

<style scoped>
.status { padding: .25rem .4rem; font-size: .85rem; max-width: 140px; }
</style>
