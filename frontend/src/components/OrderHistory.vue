<template>
  <Modal :open="open" :title="order ? `Historial de la orden #${order.code}` : 'Historial de la orden'" width="640px" @close="$emit('close')">
    <div v-if="loading" class="empty small">Cargando…</div>
    <div v-else-if="!events.length" class="empty small">Sin movimientos registrados.</div>
    <ol v-else class="history">
      <li v-for="e in events" :key="e.id" :class="['ev', e.type]">
        <div class="row small">
          <strong>{{ title(e) }}</strong>
          <span class="spacer" />
          <span class="muted">{{ when(e.created_at) }}</span>
        </div>
        <div class="small">
          <span class="muted">Por</span> {{ e.user_name }}
          <template v-if="e.from !== null || e.to !== null">
            · <span class="from">{{ value(e, e.from) }}</span> → <strong>{{ value(e, e.to) }}</strong>
          </template>
        </div>
        <div v-if="e.reason" class="small reason">Motivo: {{ e.reason }}</div>
        <div v-if="e.type === 'fired' && e.data?.items?.length" class="small muted">
          {{ e.data.items.map((i) => `${+i.quantity}× ${i.name}`).join(' · ') }}
        </div>
        <div v-if="e.type === 'shortage' && e.data?.shortages?.length" class="small reason">
          {{ e.data.shortages.map((s) => `${s.ingredient}: se necesitaba ${+s.needed} ${s.unit}, había ${+s.available} ${s.unit}`).join(' · ') }}
        </div>
      </li>
    </ol>
  </Modal>
</template>

<script setup>
import { ref, watch } from 'vue'
import { useBusiness } from '../stores/business'
import { attempt } from '../api'
import Modal from './Modal.vue'

const props = defineProps({ open: Boolean, orderId: { type: Number, default: null } })
defineEmits(['close'])

const biz = useBusiness()
const loading = ref(false)
const events = ref([])
const order = ref(null)

const KITCHEN = { draft: 'Sin marchar', pending: 'Pendiente', preparing: 'Preparando', ready: 'Listo', served: 'Entregado', shelf: 'De estante' }
const OUTCOME = { released: 'Vuelve al inventario', merma: 'Merma sin cargo', charged: 'Deuda del responsable', waived: 'Merma (sin cargo, autorizada)', cancelled: 'Anulada' }
const FIELDS = { notes: 'Notas', tab_name: 'Nombre de la cuenta', customer_id: 'Cliente', table_id: 'Mesa', discount: 'Descuento' }
const PAY = { cash: 'Efectivo', card: 'Tarjeta', transfer: 'Transferencia', credit: 'Crédito', fund: 'Saldo a favor' }

function title(e) {
  const item = e.data?.name ? `: ${e.data.name}` : ''
  switch (e.type) {
    case 'edit': return `Editó ${FIELDS[e.data?.field] || e.data?.field} (después de marchar)`
    case 'fired': return 'Marchó la orden'
    case 'kitchen_status': return `${e.data?.back ? 'Retrocedió el estado' : 'Cambio de estado'}${item}`
    case 'variation': return `Cambió la variación${item}`
    case 'item_cancelled': return `Producto anulado${item}`
    case 'cancelled': return 'Anuló la orden'
    case 'paid': return 'Cobró la orden'
    case 'shortage': return 'Marchó sin insumos suficientes'
    default: return e.type
  }
}

function value(e, v) {
  if (v === null || v === undefined || v === '') return '—'
  if (e.type === 'kitchen_status') return KITCHEN[v] || v
  if (e.type === 'item_cancelled') return KITCHEN[v] || OUTCOME[v] || v
  if (e.type === 'cancelled') return v === 'open' ? 'Abierta' : 'Anulada'
  if (e.type === 'paid') return PAY[v] || v
  if (e.type === 'edit' && e.data?.field === 'discount') return biz.money(v)
  return v
}

const when = (d) => new Date(d).toLocaleString('es', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hour12: false })

async function load() {
  if (!props.orderId) return
  loading.value = true
  const r = await attempt(() => biz.get(`orders/${props.orderId}/events`))
  loading.value = false
  events.value = r?.events || []
  order.value = r?.order || null
}

watch(() => [props.open, props.orderId], () => { if (props.open) load() }, { immediate: true })
</script>

<style scoped>
.history { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: .5rem; }
.ev { border-left: 3px solid #cbd5e1; padding: .35rem .6rem; background: #f8fafc; border-radius: 6px; }
.ev.edit { border-left-color: #f59e0b; }
.ev.variation { border-left-color: #6366f1; }
.ev.item_cancelled, .ev.cancelled { border-left-color: #ef4444; }
.ev.paid { border-left-color: #16a34a; }
.ev.shortage { border-left-color: #f97316; }
.from { text-decoration: line-through; color: #64748b; overflow-wrap: anywhere; }
.reason { color: #92400e; overflow-wrap: anywhere; }
</style>
