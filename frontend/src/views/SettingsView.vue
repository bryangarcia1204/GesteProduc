<template>
  <div class="page">
    <div class="page-head"><h1>Configuración</h1></div>
    <div class="grid grid-2">
      <div class="card">
        <h2>Negocio</h2>
        <form class="grid" @submit.prevent="saveBiz">
          <label class="field">Nombre<input v-model="bf.name" required /></label>
          <label class="field">Moneda<input v-model="bf.currency" maxlength="8" required /></label>
          <div class="small muted">
            Tipo: <strong>{{ biz.current.type_info.label }}</strong> · Base de datos del dueño: <strong>{{ biz.current.db_driver }}</strong><br />
            Módulos: {{ biz.current.modules.map((m) => MODULE_LABELS[m] || m).join(', ') }}
          </div>
          <button class="btn primary">Guardar</button>
        </form>
      </div>

      <div class="card">
        <h2>Dirección y dominio</h2>
        <p class="small muted">Aquí se muestra tu página pública y aquí entran tus trabajadores. Compártela con ellos.</p>
        <AddressList :portal="biz.current.portal" />
        <form class="grid domain" @submit.prevent="saveDomain">
          <label class="field">Dominio propio (opcional)
            <input v-model.trim="domain" placeholder="micafe.com" />
          </label>
          <div class="row">
            <button class="btn" :disabled="domain === (biz.current.domain?.name || '')">Guardar dominio</button>
            <button v-if="biz.current.domain" type="button" class="btn danger" @click="domain = ''; saveDomain()">Quitar</button>
          </div>
        </form>

        <div v-if="biz.current.domain" class="dns" :class="{ ok: biz.current.domain.verified }">
          <template v-if="biz.current.domain.verified">
            ✅ <strong>{{ biz.current.domain.name }}</strong> verificado. Tu página y el acceso de trabajadores ya funcionan ahí (con HTTPS automático).
          </template>
          <template v-else>
            <strong>Falta verificar {{ biz.current.domain.name }}.</strong> En el panel de tu proveedor de dominio crea estos registros DNS:
            <div class="table-wrap dns-wrap">
            <table class="table small">
              <thead><tr><th>Tipo</th><th>Nombre</th><th>Valor</th></tr></thead>
              <tbody>
                <tr><td>TXT</td><td><code>{{ biz.current.domain.txt_name }}</code></td><td><code class="sel">{{ biz.current.domain.txt_value }}</code></td></tr>
                <tr v-if="biz.current.domain.server_ip"><td>A</td><td><code>{{ biz.current.domain.name }}</code></td><td><code>{{ biz.current.domain.server_ip }}</code></td></tr>
                <tr><td>CNAME</td><td><code>www.{{ biz.current.domain.name }}</code></td><td><code>{{ biz.current.domain.cname_target }}</code></td></tr>
              </tbody>
            </table>
            </div>
            <p class="small muted">El TXT demuestra que el dominio es tuyo; mientras no se verifique, el dominio no muestra tu negocio. Los cambios de DNS pueden tardar unas horas.</p>
            <button class="btn primary" :disabled="verifying" @click="verifyDomain">{{ verifying ? 'Comprobando…' : 'Verificar ahora' }}</button>
          </template>
        </div>
      </div>

      <div class="card team">
        <h2>Equipo</h2>
        <p class="small muted">Las cuentas de trabajador solo sirven en este negocio y entran por su dirección; no pueden crear negocios ni ver otros.</p>
        <div class="table-wrap">
        <table class="table small team-table"><tbody>
          <tr v-for="m in members" :key="m.id">
            <td class="who">
              <strong>{{ m.name }}</strong>
              <div class="muted">{{ m.kind === 'staff' ? `usuario: ${m.username}` : m.email }}</div>
            </td>
            <td class="nowrap"><span class="badge" :class="m.kind === 'staff' ? '' : 'info'">{{ m.kind === 'staff' ? 'Trabajador' : 'Cuenta GesteProduc' }}</span></td>
            <td>
              <span v-if="m.role === 'owner'" class="badge ok">{{ ROLES.owner }}</span>
              <select v-else v-model="m.role" class="role" @change="updateMember(m, { role: m.role })">
                <option v-for="r in roleOptions" :key="r" :value="r">{{ roleLabel(r) }}</option>
              </select>
            </td>
            <td class="actions-cell">
              <div class="actions">
                <button v-if="m.kind === 'staff'" class="btn sm" title="Cambiar contraseña" @click="resetPassword(m)">🔑</button>
                <button v-if="m.role !== 'owner'" class="btn sm danger" @click="removeMember(m)">Quitar</button>
              </div>
            </td>
          </tr>
        </tbody></table>
        </div>
        <div class="tabs add-tabs">
          <button class="tab" :class="{ active: mf.kind === 'staff' }" @click="mf.kind = 'staff'">Nuevo trabajador</button>
          <button class="tab" :class="{ active: mf.kind === 'account' }" @click="mf.kind = 'account'">Socio</button>
        </div>
        <form class="form-grid" @submit.prevent="addMember">
          <template v-if="mf.kind === 'staff'">
            <label class="field">Nombre<input v-model="mf.name" required /></label>
            <label class="field">Usuario<input v-model.trim="mf.username" required minlength="3" pattern="[a-zA-Z0-9._\-]+" placeholder="ej. maria" autocomplete="off" /></label>
            <label class="field">Contraseña<input v-model="mf.password" type="password" required minlength="8" autocomplete="new-password" /></label>
          </template>
          <label v-else class="field">Correo de su cuenta<input v-model.trim="mf.email" type="email" required /></label>
          <label class="field">Rol
            <select v-model="mf.role">
              <option v-for="r in roleOptions" :key="r" :value="r">{{ roleLabel(r) }}</option>
            </select>
          </label>
          <button class="btn">Agregar al equipo</button>
        </form>
      </div>

      <div v-if="biz.has('tables')" class="card">
        <h2>Mesas</h2>
        <div class="table-wrap">
        <table class="table small tables-table">
          <thead><tr><th>Nombre</th><th>Área</th><th class="num">Puestos</th><th>Estado</th><th></th></tr></thead>
          <tbody>
            <tr v-for="t in tables" :key="t.id">
              <td><input v-model="t.name" @change="saveTable(t)" /></td>
              <td><input v-model="t.area" @change="saveTable(t)" /></td>
              <td><input v-model.number="t.seats" type="number" min="1" style="width: 70px" @change="saveTable(t)" /></td>
              <td>
                <select :value="t.out_of_service ? 'out_of_service' : 'free'" :disabled="!!t.open_order && !t.out_of_service"
                  :title="t.open_order ? 'La mesa tiene una orden abierta' : 'Una mesa fuera de servicio no se puede reservar ni abrir'"
                  @change="setTableService(t, $event)">
                  <option value="free">Disponible</option>
                  <option value="out_of_service">🚫 Fuera de servicio</option>
                </select>
              </td>
              <td class="num"><button class="btn sm danger" @click="removeTable(t)">✕</button></td>
            </tr>
          </tbody>
        </table>
        </div>
        <form class="row" style="margin-top: .8rem" @submit.prevent="addTable">
          <input v-model="tf.name" placeholder="Mesa 11" required style="flex: 2" />
          <input v-model="tf.area" placeholder="Área" style="flex: 2" />
          <input v-model.number="tf.seats" type="number" min="1" style="flex: 1" />
          <button class="btn">Agregar</button>
        </form>
      </div>

      <div v-if="biz.has('cash')" class="card">
        <h2>Caja</h2>
        <label class="row" style="gap: .5rem; align-items: flex-start">
          <input v-model="cashCfg.out_admin_only" type="checkbox" style="margin-top: .2rem" @change="saveCashCfg" />
          <span>Solo el dueño o un administrador pueden registrar <strong>salidas de efectivo</strong>
            <span class="small muted" style="display: block">Si está apagado, los cajeros también pueden, pero siempre deben escribir el motivo y la salida queda a su nombre.</span>
          </span>
        </label>
      </div>

      <div v-if="biz.current.role === 'owner'" class="card danger-zone">
        <h2>Zona peligrosa</h2>
        <p class="small muted">Eliminar el negocio borra todas sus ventas, productos e historial de la base de datos del dueño (los demás negocios no se tocan). No se puede deshacer.</p>
        <button class="btn danger solid" @click="destroy">Eliminar negocio</button>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import api, { attempt } from '../api'
import { toast } from '../composables/toast'
import { useBusiness } from '../stores/business'
import { MODULE_LABELS, ROLES } from '../modules'
import AddressList from '../components/AddressList.vue'

const biz = useBusiness()
const router = useRouter()
const bf = reactive({ name: biz.current.name, currency: biz.current.currency })
const domain = ref(biz.current.domain?.name || '')
const verifying = ref(false)
const members = ref([])
const tables = ref([])
const mf = reactive({ kind: 'staff', name: '', username: '', email: '', password: '', role: 'cajero' })
const roleOptions = computed(() => ['admin', 'cajero', 'mesero', ...(biz.has('kitchen') ? ['cocina'] : [])])
const roleLabel = (r) => (r === 'cocina' ? biz.kitchenLabel : ROLES[r])
const tf = reactive({ name: '', area: 'Salón', seats: 4 })
const cashCfg = reactive({ out_admin_only: false })
async function saveCashCfg() {
  const r = await attempt(() => biz.put('cash/settings', { out_admin_only: cashCfg.out_admin_only }), 'Guardado')
  if (r) Object.assign(cashCfg, r)
  else cashCfg.out_admin_only = !cashCfg.out_admin_only
}
const base = `/businesses/${biz.slug}`

async function load() {
  members.value = (await api.get(`${base}/members`)).data
  if (biz.has('tables')) tables.value = await biz.get('tables')
  if (biz.has('cash')) Object.assign(cashCfg, await biz.get('cash/settings'))
}
async function saveBiz() {
  const r = await attempt(() => api.put(base, bf), 'Guardado')
  if (r) Object.assign(biz.current, { name: r.data.name, currency: r.data.currency })
}
async function saveDomain() {
  const r = await attempt(() => api.put(base, { custom_domain: domain.value || null }), domain.value ? 'Dominio guardado' : 'Dominio quitado')
  if (r) applyBiz(r.data)
}
function applyBiz(data) {
  Object.assign(biz.current, { portal: data.portal, domain: data.domain })
  domain.value = data.domain?.name || ''
}
async function verifyDomain() {
  verifying.value = true
  const r = await attempt(() => api.post(`${base}/domain/verify`), 'Dominio verificado')
  verifying.value = false
  if (r) applyBiz(r.data)
}
async function addMember() {
  const body = mf.kind === 'staff'
    ? { kind: 'staff', name: mf.name, username: mf.username, password: mf.password, role: mf.role }
    : { kind: 'account', email: mf.email, role: mf.role }
  if (await attempt(() => api.post(`${base}/members`, body), 'Agregado al equipo')) {
    Object.assign(mf, { name: '', username: '', email: '', password: '' })
    load()
  }
}
const updateMember = (m, body) => attempt(() => api.put(`${base}/members/${m.id}`, body), 'Actualizado')
async function resetPassword(m) {
  const password = prompt(`Nueva contraseña para ${m.name} (mínimo 8 caracteres):`)
  if (password) await updateMember(m, { password })
}
async function removeMember(m) {
  const msg = m.kind === 'staff' ? `¿Eliminar la cuenta de ${m.name}? Ya no podrá entrar.` : `¿Quitar a ${m.name} de este negocio?`
  if (confirm(msg) && (await attempt(() => api.delete(`${base}/members/${m.id}`)))) load()
}
const saveTable = (t) => attempt(() => biz.put(`tables/${t.id}`, { name: t.name, area: t.area, seats: t.seats }))
// estado manual: una mesa fuera de servicio no se puede reservar ni abrir (solo dueño/admin)
async function setTableService(t, e) {
  const r = await attempt(() => biz.put(`tables/${t.id}`, { status: e.target.value }), e.target.value === 'free' ? 'Mesa disponible' : 'Mesa fuera de servicio')
  if (r?.warning) toast(r.warning, 'error', 8000)
  if (!r) e.target.value = t.out_of_service ? 'out_of_service' : 'free'
  else t.out_of_service = e.target.value === 'out_of_service'
}
async function addTable() {
  if (await attempt(() => biz.post('tables', tf))) { tf.name = ''; load() }
}
async function removeTable(t) {
  if (confirm(`¿Eliminar ${t.name}?`) && (await attempt(() => biz.del(`tables/${t.id}`)))) load()
}
async function destroy() {
  const name = prompt(`Escribe "${biz.current.name}" para confirmar la eliminación:`)
  if (name !== biz.current.name) return
  if (await attempt(() => api.delete(base), 'Negocio eliminado')) {
    biz.current = null
    router.push('/')
  }
}

onMounted(load)
</script>

<style scoped>
.danger-zone { border-color: #fecaca; }
.domain { margin-top: 1rem; }
.domain p { margin: 0; }
.dns { margin-top: 1rem; padding: .8rem; border-radius: 8px; background: #fef3c7; font-size: .9rem; }
.dns.ok { background: #dcfce7; }
.dns-wrap { margin: .6rem 0; background: #fff; border-radius: 6px; }
.dns .table { min-width: 420px; }
.dns code { word-break: break-all; }
.dns p { margin: 0 0 .6rem; }
.sel { user-select: all; }
.role { padding: .25rem .4rem; width: auto; }
.nowrap { white-space: nowrap; }
.team-table { min-width: 460px; }
.team-table .who { min-width: 130px; overflow-wrap: anywhere; }
.actions-cell { width: 1%; white-space: nowrap; }
.actions { display: flex; gap: .35rem; justify-content: flex-end; flex-wrap: nowrap; }
.tables-table { min-width: 500px; }
.tables-table td:nth-child(1) input, .tables-table td:nth-child(2) input { min-width: 100px; }
.add-tabs { margin: 1rem 0 .7rem; }
</style>
