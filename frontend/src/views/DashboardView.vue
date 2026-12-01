<template>
  <div class="page">
    <div class="page-head">
      <h1>Inicio</h1>
      <span class="badge">{{ biz.current.type_info.icon }} {{ biz.current.type_info.label }}</span>
      <span class="spacer" />
      <RouterLink v-if="biz.has('pos') && biz.can('owner','admin','cajero','mesero')" class="btn primary" :to="{ name: 'pos' }">🧾 Nueva venta</RouterLink>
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
import StatTile from '../components/StatTile.vue'
import ColumnChart from '../components/ColumnChart.vue'
import RankList from '../components/RankList.vue'

const biz = useBusiness()
const d = ref(null)
const days = ['dom', 'lun', 'mar', 'mié', 'jue', 'vie', 'sáb']

const week = computed(() => (d.value?.last_7_days || []).map((x) => {
  const dt = new Date(x.date + 'T12:00:00')
  return { label: dt.toLocaleDateString('es', { weekday: 'long', day: 'numeric', month: 'short' }), short: days[dt.getDay()], value: x.total, extra: `${x.orders} órdenes` }
}))
const top = computed(() => (d.value?.top_products_today || []).map((p) => ({ label: p.name, value: p.total, extra: `${+p.quantity} u.` })))

onMounted(async () => { d.value = await biz.get('dashboard') })
</script>

<style scoped>
.alert { margin-bottom: 1rem; background: #fffbeb; border-color: #fde68a; }
</style>
