<template>
  <section v-if="report && report.total" id="anulaciones-sospechosas" class="card suspicious">
    <div class="row">
      <h2 style="margin: 0">⚠️ Anulaciones para revisar</h2>
      <span class="spacer" />
      <span class="small muted">Últimos {{ report.days }} días</span>
    </div>
    <p class="small muted">
      Productos que pasaron a "preparando" o "listo" y luego se anularon (quedan como merma, no como deuda) por la misma persona
      o en menos de {{ report.window_minutes }} min. No es una acusación: revisa el historial de cada orden.
    </p>
    <div v-for="u in report.users" :key="u.user_id" class="user">
      <button class="row head" @click="openUser = openUser === u.user_id ? null : u.user_id">
        <strong>{{ u.name }}</strong>
        <span class="badge warn">{{ u.count }} {{ u.count === 1 ? 'caso' : 'casos' }}</span>
        <span v-if="u.same_user" class="badge danger">{{ u.same_user }} preparado y anulado por la misma persona</span>
        <span class="spacer" />
        <span class="small">{{ biz.money(u.total) }}</span>
        <span class="small muted">{{ openUser === u.user_id ? '▲' : '▼' }}</span>
      </button>
      <div v-if="openUser === u.user_id" class="table-wrap">
        <table class="small">
          <thead><tr><th>Orden</th><th>Producto</th><th>Pasó a</th><th>Por</th><th>Anuló</th><th>Minutos</th><th>Motivo</th></tr></thead>
          <tbody>
            <tr v-for="c in u.cases" :key="c.order_item_id">
              <td><button class="btn sm ghost" @click="historyOf = c.order_id">#{{ c.order_code || c.order_id }}</button></td>
              <td>{{ c.name }}</td>
              <td>{{ c.state === 'ready' ? 'Listo' : 'Preparando' }}</td>
              <td>{{ c.moved_by_name }}</td>
              <td>{{ c.cancelled_by_name }} <span class="muted">{{ when(c.cancelled_at) }}</span></td>
              <td>{{ c.minutes }}</td>
              <td class="reason">{{ c.reason }}</td>
            </tr>
          </tbody>
        </table>
      </div>
    </div>
    <OrderHistory :open="!!historyOf" :order-id="historyOf" @close="historyOf = null" />
  </section>
</template>

<script setup>
import { nextTick, onMounted, ref } from 'vue'
import { useBusiness } from '../stores/business'
import OrderHistory from './OrderHistory.vue'

const biz = useBusiness()
const report = ref(null)
const openUser = ref(null)
const historyOf = ref(null)

const when = (d) => new Date(d).toLocaleString('es', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hour12: false })

onMounted(async () => {
  if (!biz.can('owner', 'admin')) return
  try { report.value = await biz.get('audit/suspicious') } catch { /* silent */ }
  // coming from the Dashboard notice: bring the section into view once it is rendered
  if (location.hash === '#anulaciones-sospechosas') nextTick(() => document.getElementById('anulaciones-sospechosas')?.scrollIntoView({ behavior: 'smooth' }))
})
</script>

<style scoped>
.suspicious { margin: 1rem 0; background: #fffbeb; border-color: #fde68a; }
.user { border-top: 1px solid #fde68a; padding-top: .5rem; margin-top: .5rem; }
.head { width: 100%; gap: .5rem; background: none; border: 0; padding: .2rem 0; font: inherit; cursor: pointer; text-align: left; flex-wrap: wrap; }
.table-wrap { overflow-x: auto; margin-top: .4rem; }
.reason { overflow-wrap: anywhere; }
</style>
