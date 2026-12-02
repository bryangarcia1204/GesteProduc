<template>
  <div class="page">
    <div class="page-head">
      <h1>Inicio</h1>
      <span class="badge">{{ biz.current.type_info.icon }} {{ biz.current.type_info.label }}</span>
      <span class="spacer" />
      <RouterLink v-if="biz.has('pos') && biz.can('owner','admin','cajero','mesero')" class="btn primary" :to="{ name: 'pos' }">🧾 Nueva venta</RouterLink>
    </div>
    <div v-if="pendingFindings > 0 && biz.can('owner','admin')" class="card alert row">
      ⚠️ {{ pendingFindings }} {{ pendingFindings === 1 ? 'caso' : 'casos' }} de cierre de turno por revisar
      <span class="spacer" />
      <RouterLink class="btn sm primary" :to="{ name: 'debts' }">Revisar</RouterLink>
    </div>
    <div v-if="suspicious > 0 && biz.can('owner','admin')" class="card alert row">
      ⚠️ {{ suspicious }} {{ suspicious === 1 ? 'producto preparado y anulado' : 'productos preparados y anulados' }} en 30 días para revisar
      <span class="spacer" />
      <RouterLink class="btn sm" :to="{ name: 'debts', hash: '#anulaciones-sospechosas' }">Revisar</RouterLink>
    </div>
    <div v-if="myDebt > 0" class="card alert row" :class="{ 'alert-danger': myOverdue }">
      <template v-if="myOverdue">⛔ <strong>Tienes deudas vencidas</strong>. Total pendiente: {{ biz.money(myDebt) }}</template>
      <template v-else>⚠️ Tienes deudas pendientes por {{ biz.money(myDebt) }}</template>
      <span class="spacer" />
      <RouterLink class="btn sm primary" :to="{ name: 'debts' }">Ver deudas</RouterLink>
    </div>
    <div v-if="staffOwed > 0 && biz.can('owner','admin')" class="card alert row small">
      ⚠️ {{ myDebt > 0 ? 'El resto del personal' : 'El personal' }} debe al negocio {{ biz.money(staffOwed) }}{{ myDebt > 0 ? ' (sin contar tu deuda)' : ' en total' }}.
      <span class="spacer" />
      <RouterLink class="btn sm" :to="{ name: 'debts' }">Ver deudas del personal</RouterLink>
    </div>
    <div v-if="!d" class="empty">Cargando…</div>
    <template v-else>
      <div v-if="!d.cash_open && biz.can('owner','admin','cajero')" class="card alert row">
        ⚠️ La caja está cerrada. Ábrela para poder cobrar.
        <span class="spacer" />
        <RouterLink class="btn sm primary" :to="{ name: 'cash' }">Abrir caja</RouterLink>
      </div>
      <div class="grid grid-tiles">
        <StatTile label="Ventas de hoy" :value="biz.money(d.today.sales)" :hint="`${d.today.orders} órdenes`" />
        <StatTile label="Ticket promedio" :value="biz.money(d.today.avg_ticket)" />
        <StatTile label="Órdenes abiertas" :value="d.open_orders" />
        <StatTile v-if="d.tables_occupied !== undefined" label="Mesas ocupadas" :value="d.tables_occupied" />
        <StatTile v-if="d.kitchen_pending !== undefined" :label="`Pendientes en ${biz.kitchenLabel.toLowerCase()}`" :value="d.kitchen_pending" />
        <StatTile v-if="d.reservations_today !== undefined" label="Reservaciones hoy" :value="d.reservations_today" />
        <StatTile v-if="d.receivables !== undefined" label="Cuentas por cobrar" :value="biz.money(d.receivables)" />
        <StatTile label="Productos con stock bajo" :value="d.low_stock" :tone="d.low_stock ? 'warn' : null" :hint="d.low_stock ? '⚠ revisar inventario' : 'Todo en orden'" />
      </div>
      <div class="grid grid-2" style="margin-top: 1rem">
        <div class="card">
          <ColumnChart title="Ventas de los últimos 7 días" :data="week" :format="biz.money" label-header="Día" />
        </div>
        <div class="card">
          <RankList title="Más vendidos hoy" :items="top" :format="biz.money" />
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useBusiness } from '../stores/business'
import { useAuth } from '../stores/auth'
import StatTile from '../components/StatTile.vue'
import ColumnChart from '../components/ColumnChart.vue'
import RankList from '../components/RankList.vue'

const biz = useBusiness()
const auth = useAuth()
const d = ref(null)
const myDebt = ref(0)
const staffOwed = ref(0)
const myOverdue = ref(false)
const pendingFindings = ref(0)
const suspicious = ref(0)
const days = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb']

const week = computed(() => (d.value?.last_7_days || []).map((x) => {
  const dt = new Date(x.date + 'T12:00:00')
  return { label: dt.toLocaleDateString('es', { weekday: 'long', day: 'numeric', month: 'short' }), short: days[dt.getDay()], value: x.total, extra: `${x.orders} órdenes` }
}))
const top = computed(() => (d.value?.top_products_today || []).map((p) => ({ label: p.name, value: p.total, extra: `${+p.quantity} u.` })))

onMounted(async () => {
  loadDebts()
  d.value = await biz.get('dashboard')
})

async function loadDebts() {
  try {
    const mine = await biz.get('debts', { status: 'open' })
    const uid = auth.user?.id
    // owner/admin receive everyone's debts: only count the ones of the logged-in user
    const own = mine.filter((x) => !biz.can('owner', 'admin') || x.user_id === uid)
    myDebt.value = own.reduce((a, x) => a + Number(x.balance || 0), 0)
    myOverdue.value = own.some((x) => x.overdue)
  } catch { /* silent */ }
  if (biz.can('owner', 'admin')) {
    try {
      // the viewer's own debt already has its notice above: the business-wide one shows only the others'
      const s = await biz.get('debts/summary')
      const ownBalance = Number((s.by_user || []).find((w) => w.user_id === auth.user?.id)?.balance || 0)
      staffOwed.value = Math.max(0, Math.round((Number(s.total || 0) - ownBalance) * 100) / 100)
    } catch { /* silent */ }
    try { pendingFindings.value = (await biz.get('shift-findings', { status: 'pending' })).length } catch { /* silent */ }
    try { suspicious.value = Number((await biz.get('audit/suspicious')).total || 0) } catch { /* silent */ }
  }
}
</script>

<style scoped>
.alert { margin-bottom: 1rem; background: #fffbeb; border-color: #fde68a; }
.alert.alert-danger { background: #fef2f2; border-color: #fca5a5; color: #991b1b; }
</style>
