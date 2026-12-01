<template>
  <div class="page">
    <div class="page-head">
      <h1>Reportes de ventas</h1>
      <span class="spacer" />
      <div class="tabs">
        <button v-for="p in presets" :key="p.days" class="tab" :class="{ active: preset === p.days }" @click="setPreset(p.days)">{{ p.label }}</button>
      </div>
      <input v-model="from" type="date" style="max-width: 160px" @change="preset = null; load()" />
      <input v-model="to" type="date" style="max-width: 160px" @change="preset = null; load()" />
    </div>
    <div v-if="!r" class="empty">Cargando…</div>
    <template v-else>
      <div class="grid grid-tiles">
        <StatTile label="Ventas" :value="biz.money(r.totals.sales)" :hint="`${r.totals.orders} órdenes`" />
        <StatTile label="Ticket promedio" :value="biz.money(r.totals.avg_ticket)" />
        <StatTile label="Costo estimado" :value="biz.money(r.totals.estimated_cost)" />
        <StatTile label="Ganancia estimada" :value="biz.money(r.totals.estimated_profit)" :hint="r.totals.sales ? `Margen ${Math.round((r.totals.estimated_profit / r.totals.sales) * 100)}%` : ''" />
        <StatTile label="Descuentos" :value="biz.money(r.totals.discounts)" />
      </div>
      <div class="card" style="margin-top: 1rem">
        <ColumnChart title="Ventas por día" :data="byDay" :format="biz.money" label-header="Día" />
      </div>
      <div class="grid grid-2" style="margin-top: 1rem">
        <div class="card"><ColumnChart title="Ventas por hora del día" :data="byHour" :format="biz.money" label-header="Hora" :height="170" /></div>
        <div class="card"><RankList title="Por método de pago" :items="r.by_method.map((m) => ({ label: PAY_METHODS[m.method] || m.method, value: m.total, extra: `${m.orders} órd.` }))" :format="biz.money" /></div>
        <div class="card"><RankList title="Productos más vendidos" :items="r.top_products.map((p) => ({ label: p.name, value: p.total, extra: `${+p.quantity} u.` }))" :format="biz.money" /></div>
        <div class="card">
          <RankList title="Por categoría" :items="r.by_category.map((c) => ({ label: c.category, value: c.total, extra: `${+c.quantity} u.` }))" :format="biz.money" />
          <RankList v-if="r.by_type.length > 1" title="Por tipo de orden" :items="r.by_type.map((t) => ({ label: ORDER_TYPES[t.type] || t.type, value: t.total, extra: `${t.orders} órd.` }))" :format="biz.money" style="margin-top: 1.2rem" />
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
import { computed, onMounted, ref } from 'vue'
import { useBusiness } from '../stores/business'
import { ORDER_TYPES, PAY_METHODS } from '../modules'
import StatTile from '../components/StatTile.vue'
import ColumnChart from '../components/ColumnChart.vue'
import RankList from '../components/RankList.vue'

const biz = useBusiness()
const r = ref(null)
const iso = (d) => new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10)
const presets = [{ days: 1, label: 'Hoy' }, { days: 7, label: '7 días' }, { days: 30, label: '30 días' }, { days: 90, label: '90 días' }]
const preset = ref(30)
const to = ref(iso(new Date()))
const from = ref(iso(new Date(Date.now() - 29 * 864e5)))

const byDay = computed(() => (r.value?.by_day || []).map((d) => {
  const dt = new Date(d.date + 'T12:00:00')
  return { label: dt.toLocaleDateString('es', { weekday: 'short', day: 'numeric', month: 'short' }), short: dt.getDate(), value: d.total, extra: `${d.orders} órdenes` }
}))
const byHour = computed(() => (r.value?.by_hour || []).map((h) => ({ label: `${h.hour}:00 – ${h.hour}:59`, short: h.hour, value: h.total })))

function setPreset(days) {
  preset.value = days
  to.value = iso(new Date())
  from.value = iso(new Date(Date.now() - (days - 1) * 864e5))
  load()
}
async function load() { r.value = await biz.get('reports/sales', { from: from.value, to: to.value }) }
onMounted(load)
</script>
