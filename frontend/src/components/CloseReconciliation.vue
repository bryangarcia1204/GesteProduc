<template>
  <div class="table-wrap" style="max-height: 320px; overflow: auto">
    <table class="table small">
      <thead><tr><th>Producto</th><th class="num">Apertura</th><th class="num">Ventas / consumo</th><th class="num">Otros mov.</th><th class="num">Esperado</th><th class="num">Contado</th><th class="num">Diferencia</th></tr></thead>
      <tbody>
        <tr v-for="r in rows" :key="r.product_id">
          <td>{{ r.name }} <span class="muted small">{{ r.unit }}</span></td>
          <td class="num">{{ n(r.opening) }}</td>
          <td class="num">{{ n(sold(r)) }}</td>
          <td class="num">{{ n(others(r)) }}</td>
          <td class="num">{{ n(r.expected) }}</td>
          <td class="num">{{ r.counted == null ? '—' : n(r.counted) }}</td>
          <td class="num"><span v-if="r.counted != null" class="badge" :class="r.difference === 0 ? 'ok' : r.difference > 0 ? 'info' : 'danger'">{{ r.difference > 0 ? '+' : '' }}{{ n(r.difference) }}</span><span v-else>—</span></td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<script setup>
/** Inventory reconciliation of a shift close: opening, sales, other movements, expected vs counted. */
defineProps({ rows: { type: Array, default: () => [] } })

const n = (v) => Math.round((Number(v) || 0) * 10000) / 10000
const sold = (r) => (r.movements?.sale || 0) + (r.movements?.production || 0)
const others = (r) => Object.entries(r.movements || {}).reduce((a, [k, v]) => (k === 'sale' || k === 'production' ? a : a + Number(v || 0)), 0)
</script>
