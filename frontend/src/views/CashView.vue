<template>
  <div class="page">
    <div class="page-head">
      <h1>Caja</h1>
      <span v-if="s" class="badge ok">Abierta desde {{ fmt(s.opened_at) }}</span>
      <span v-else-if="loaded" class="badge danger">Cerrada</span>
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
              <button type="button" class="tab" :class="{ active: mv.type === 'out' }" :disabled="outBlocked" @click="mv.type = 'out'">Salida / gasto</button>
            </div>
            <div v-if="outBlocked" class="muted small">Solo el dueño o un administrador puede registrar salidas de efectivo en este negocio.</div>
            <div class="form-grid">
              <label class="field">Monto<input v-model.number="mv.amount" type="number" min="0.01" step="0.01" required /></label>
              <label class="field">{{ reasonRequired ? 'Motivo (obligatorio)' : 'Motivo' }}<input v-model="mv.reason" :required="reasonRequired" :minlength="mv.type === 'out' && !isAdmin ? 3 : null" maxlength="190" placeholder="Ej. compra de hielo" /></label>
            </div>
            <div v-if="mv.type === 'out' && !isAdmin" class="muted small">La salida queda registrada a tu nombre y aparece en el cierre del turno.</div>
            <button class="btn" :disabled="mv.type === 'out' && outBlocked">Registrar</button>
          </form>
          <div v-if="s.movements.length" class="table-wrap" style="margin-top: 1rem"><table class="table small">
            <thead><tr><th>Hora</th><th>Motivo</th><th>Quién</th><th class="num">Monto</th></tr></thead>
            <tbody>
              <tr v-for="m in s.movements" :key="m.id">
                <td>{{ fmt(m.created_at) }}</td><td>{{ m.reason || '—' }}</td><td>{{ m.user_name || '—' }}</td>
                <td class="num" :style="{ color: m.type === 'in' ? 'var(--ok)' : 'var(--danger)' }">{{ m.type === 'in' ? '+' : '−' }}{{ biz.money(m.amount) }}</td>
              </tr>
            </tbody>
          </table></div>
        </div>
        <div class="card">
          <h2>Cerrar turno</h2>
          <form class="grid" @submit.prevent="startClose">
            <label class="field">Efectivo contado<input v-model.number="closing" type="number" min="0" step="0.01" required /></label>
            <div v-if="hasClosing" class="diff" :class="diff === 0 ? 'ok' : diff > 0 ? 'info' : 'bad'">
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
            <button class="btn primary" :disabled="!hasClosing || loadingSheet">{{ loadingSheet ? 'Cargando…' : 'Cerrar turno…' }}</button>
            <div class="muted small">El cierre incluye el conteo a ciegas del inventario y la revisión de las órdenes abiertas.</div>
          </form>
        </div>
      </div>
    </template>

    <div v-if="isAdmin" class="card" style="margin-top: 1rem">
      <h2>Historial de cierres</h2>
      <div class="table-wrap">
        <table class="table">
          <thead><tr><th>Cierre</th><th>Abrió / cerró</th><th class="num">Ventas</th><th class="num">Esperado</th><th class="num">Contado</th><th class="num">Diferencia</th><th class="num">Faltantes</th><th class="num">Deudas</th><th></th></tr></thead>
          <tbody>
            <tr v-for="h in history" :key="h.id">
              <td>{{ fmt(h.closed_at) }}<div class="muted small">desde {{ fmt(h.opened_at) }}</div></td>
              <td>{{ h.opened_by_name }}<div v-if="h.closed_by_name !== h.opened_by_name" class="muted small">cerró {{ h.closed_by_name }}</div></td>
              <td class="num">{{ biz.money(h.sales_total) }}</td>
              <td class="num">{{ biz.money(h.expected_cash) }}</td>
              <td class="num">{{ biz.money(h.closing_amount) }}</td>
              <td class="num"><span class="badge" :class="h.difference === 0 ? 'ok' : h.difference > 0 ? 'info' : 'danger'">{{ biz.money(h.difference) }}</span></td>
              <td class="num">
                <span v-if="h.skip_count" class="badge warn">sin conteo</span>
                <span v-else-if="h.stock_shortages" class="badge danger">{{ h.stock_shortages }}</span>
                <span v-else-if="h.has_report" class="muted">0</span><span v-else class="muted">—</span>
              </td>
              <td class="num"><template v-if="h.debts_count">{{ h.debts_count }} · {{ biz.money(h.debts_total) }}</template><span v-else class="muted">—</span></td>
              <td class="num"><button class="btn sm" @click="openDetail(h)">Ver</button></td>
            </tr>
          </tbody>
        </table>
        <div v-if="!history.length" class="empty small">Sin cierres anteriores</div>
      </div>
    </div>

    <!-- Cierre de turno -->
    <Modal :open="showClose" title="Cierre de turno" width="960px" @close="showClose = false">
      <div v-if="sheet" class="grid" style="gap: 1.2rem">
        <section v-if="sheet.orders.length">
          <h3>A. Órdenes abiertas</h3>
          <div class="diff bad small" style="margin-bottom: .6rem">
            <strong>Atención:</strong> cerrar el turno con órdenes abiertas tiene consecuencias. Las marchadas sin cobrar se cargan como deuda al responsable del turno
            (salvo que un administrador las deje para el siguiente turno) y las que quedaron sin marchar las revisará el dueño o administrador.
          </div>
          <div class="table-wrap">
            <table class="table small">
              <thead><tr><th>Orden</th><th>Tipo / mesa / cliente</th><th class="num">Total</th><th>Situación</th></tr></thead>
              <tbody>
                <tr v-for="o in sheet.orders" :key="o.id">
                  <td><strong>{{ o.code }}</strong><div class="muted small">{{ o.items }} línea(s)</div></td>
                  <td>
                    {{ orderLabel(o) }}
                  </td>
                  <td class="num">{{ biz.money(o.total) }}<div v-if="o.kind === 'marchada'" class="muted small">marchado {{ biz.money(o.fired_total) }}</div></td>
                  <td>
                    <template v-if="o.kind === 'credit'">
                      <span class="badge info">Deuda del cliente: sigue abierta</span>
                    </template>
                    <template v-else-if="o.kind === 'marchada'">
                      <span class="badge danger">Marchada sin cobrar: se cobra al responsable</span>
                      <label v-if="isAdmin" class="row small" style="margin-top: .4rem; gap: .4rem">
                        <input v-model="carry" type="checkbox" :value="o.id" /> Dejar para el siguiente turno
                      </label>
                    </template>
                    <template v-else>
                      <span class="badge warn">Sin marchar</span>
                      <label class="field small" style="margin-top: .4rem">Explica por qué quedó sin marchar
                        <textarea v-model="explanations[o.id]" rows="2" required />
                      </label>
                      <div class="muted small">El dueño o administrador decidirá si se te cobra.</div>
                    </template>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
          <label class="row" style="gap: .5rem; margin-top: .6rem"><input v-model="consequences" type="checkbox" /> <strong>Entiendo las consecuencias</strong></label>
        </section>

        <section>
          <h3>{{ sheet.orders.length ? 'B. ' : 'A. ' }}Conteo de inventario (a ciegas)</h3>
          <p class="muted small" style="margin-top: 0">Cuenta lo que hay en el estante. No se muestra lo que dice el sistema.</p>
          <div v-if="isAdmin" class="row" style="gap: 1rem; flex-wrap: wrap; margin-bottom: .6rem">
            <label class="row small" style="gap: .4rem"><input v-model="skipCount" type="checkbox" /> Omitir el conteo de inventario</label>
            <label class="field" style="min-width: 220px">Plazo de devolución del producto (días)
              <input v-model.number="returnDays" type="number" min="1" max="60" step="1" />
            </label>
          </div>
          <div class="row" style="gap: .8rem; flex-wrap: wrap; margin-bottom: .5rem">
            <form class="row scan" style="gap: .4rem" @submit.prevent="scan">
              <input ref="scanInput" v-model.trim="scanCode" placeholder="Código de barras o nombre exacto" :disabled="skipCount" style="max-width: 240px" autocomplete="off" />
              <button class="btn sm" :disabled="skipCount || !scanCode">Leer</button>
            </form>
            <label class="row small" style="gap: .3rem"><input v-model="scanAdds" type="checkbox" :disabled="skipCount" /> Cada lectura suma 1</label>
            <span class="spacer" />
            <span v-if="!skipCount" class="small" :class="uncounted ? 'muted' : ''">
              <strong>{{ countedN }}</strong> de {{ sheet.products.length }} contados<template v-if="uncounted"> · {{ uncounted }} sin contar</template><template v-else> ✔</template>
            </span>
            <span v-else class="badge warn">Conteo omitido</span>
          </div>
          <div v-if="scanMsg" class="small" :class="scanMsg.ok ? 'muted' : 'scan-bad'" style="margin-bottom: .4rem">{{ scanMsg.text }}</div>
          <div v-if="groups.length > 1" class="chips" :class="{ dim: skipCount }">
            <button type="button" class="chip" :class="{ active: catFilter === 'all' }" @click="catFilter = 'all'">Todas <span class="muted">{{ countedN }}/{{ sheet.products.length }}</span></button>
            <button v-for="g in groups" :key="g.key" type="button" class="chip" :class="{ active: catFilter === g.key, done: g.done === g.total }" @click="catFilter = g.key">
              {{ g.name }} <span class="muted">{{ g.done }}/{{ g.total }}</span>
            </button>
          </div>
          <div class="row" style="gap: .8rem; flex-wrap: wrap; margin-bottom: .5rem">
            <input v-model="filter" type="search" placeholder="Buscar producto…" style="max-width: 260px" :disabled="skipCount" />
            <label class="row small" style="gap: .3rem"><input v-model="onlyMissing" type="checkbox" :disabled="skipCount" /> Solo sin contar</label>
            <span class="spacer" />
            <span v-if="draftSavedAt && !skipCount" class="muted small">Progreso guardado en este navegador</span>
            <button v-if="countedN && !skipCount" type="button" class="btn sm ghost" @click="resetCount">Borrar conteo</button>
          </div>
          <div class="table-wrap" :class="{ dim: skipCount }" style="max-height: 340px; overflow: auto">
            <table class="table small">
              <thead><tr><th>Producto</th><th>Unidad</th><th class="num" style="width: 140px">Contado</th></tr></thead>
              <tbody>
                <template v-for="g in visibleGroups" :key="g.key">
                  <tr v-if="visibleGroups.length > 1 || groups.length > 1" class="group-row"><td colspan="3"><strong>{{ g.name }}</strong> <span class="muted small">{{ g.done }}/{{ g.total }} contados</span></td></tr>
                  <tr v-for="p in g.items" :key="p.id" :class="{ flash: flashId === p.id }">
                    <td>{{ p.name }} <span v-if="p.is_ingredient" class="badge">insumo</span><div v-if="p.barcode" class="muted small">{{ p.barcode }}</div></td>
                    <td>{{ p.unit || '—' }}</td>
                    <td class="num"><input :id="`count-${p.id}`" v-model.number="counts[p.id]" type="number" min="0" step="any" :disabled="skipCount" style="width: 110px; text-align: right" :class="{ missing: !skipCount && !isNum(counts[p.id]) }" /></td>
                  </tr>
                </template>
              </tbody>
            </table>
            <div v-if="!visibleProducts.length" class="empty small">{{ sheet.products.length ? (onlyMissing && !uncounted ? 'Todo contado ✔' : 'Sin coincidencias') : 'No hay productos con control de inventario' }}</div>
          </div>
        </section>

        <section>
          <h3>{{ sheet.orders.length ? 'C. ' : 'B. ' }}Efectivo</h3>
          <div class="small">Contado: <strong>{{ biz.money(closing) }}</strong> · Diferencia: <strong>{{ diff > 0 ? '+' : '' }}{{ biz.money(diff) }}</strong></div>
        </section>
      </div>
      <template #footer>
        <span v-if="blocker" class="muted small" style="margin-right: .8rem">{{ blocker }}</span>
        <button class="btn" :disabled="submitting" @click="showClose = false">Cancelar</button>
        <button class="btn primary" :disabled="!!blocker || submitting" @click="submitClose">{{ submitting ? 'Cerrando…' : 'Confirmar cierre' }}</button>
      </template>
    </Modal>

    <!-- Resultado -->
    <Modal :open="!!result" title="Resultado del cierre" width="960px" @close="result = null">
      <div v-if="result" class="grid" style="gap: 1rem">
        <div class="diff" :class="cashDiff === 0 ? 'ok' : cashDiff > 0 ? 'info' : 'bad'">
          Efectivo: diferencia <strong>{{ cashDiff > 0 ? '+' : '' }}{{ biz.money(cashDiff) }}</strong>
          {{ cashDiff === 0 ? '✔ Cuadra' : cashDiff > 0 ? '(sobrante)' : '(faltante, registrado como deuda)' }}
        </div>

        <div v-if="cashDiff < 0 && result.outflows?.length" class="small">
          <strong>Salidas de efectivo del turno</strong>
          <div class="table-wrap" style="margin-top: .4rem">
            <table class="table small">
              <thead><tr><th>Hora</th><th>Motivo</th><th>Quién</th><th class="num">Monto</th></tr></thead>
              <tbody>
                <tr v-for="m in result.outflows" :key="m.id"><td>{{ fmt(m.created_at) }}</td><td>{{ m.reason || '—' }}</td><td>{{ m.user_name || '—' }}</td><td class="num">{{ biz.money(m.amount) }}</td></tr>
              </tbody>
            </table>
          </div>
        </div>

        <div v-if="orderSummary.length" class="small">
          <strong>Órdenes abiertas:</strong>
          <ul style="margin: .3rem 0 0 1.2rem; padding: 0"><li v-for="x in orderSummary" :key="x">{{ x }}</li></ul>
        </div>

        <div v-if="result.findings?.length" class="diff info small">
          {{ result.findings.length }} orden(es) sin marchar pendientes de revisión del administrador.
        </div>

        <div v-if="result.reconciliation?.length">
          <strong>Conciliación de inventario</strong>
          <div style="margin-top: .4rem"><CloseReconciliation :rows="result.reconciliation" /></div>
          <div v-if="shortages" class="diff bad small" style="margin-top: .5rem">
            Los faltantes se registraron como deuda con plazo para devolver el producto{{ dueText ? ` (hasta el ${dueText})` : '' }} o pagarlo.
          </div>
        </div>

        <div v-if="result.debts?.length || result.debt">
          <strong>Deudas generadas</strong>
          <div class="table-wrap" style="margin-top: .4rem">
            <table class="table small">
              <thead><tr><th>Concepto</th><th class="num">Monto</th></tr></thead>
              <tbody>
                <tr v-for="d in allDebts" :key="d.id"><td>{{ d.concept || d.description || d.kind }}</td><td class="num">{{ biz.money(d.amount) }}</td></tr>
              </tbody>
            </table>
          </div>
          <RouterLink :to="{ name: 'debts' }" @click="result = null">Ver deudas</RouterLink>
        </div>
      </div>
      <template #footer><button class="btn primary" @click="result = null">Cerrar</button></template>
    </Modal>

    <!-- Detalle de un cierre anterior -->
    <Modal :open="!!detail" :title="detail ? `Cierre #${detail.close.id} · ${fmt(detail.close.closed_at)}` : ''" width="960px" @close="detail = null">
      <div v-if="detail" class="grid" style="gap: 1rem">
        <div class="small">
          Abrió <strong>{{ detail.close.opened_by_name }}</strong> el {{ fmt(detail.close.opened_at) }} ·
          cerró <strong>{{ detail.close.closed_by_name }}</strong> el {{ fmt(detail.close.closed_at) }} ·
          responsable <strong>{{ detail.report.responsible_name || detail.close.responsible_name }}</strong>
          <div v-if="detail.close.notes" class="muted">Notas: {{ detail.close.notes }}</div>
        </div>
        <div v-if="detail.report.legacy" class="diff info small">Este cierre es anterior al registro de la conciliación: solo se muestran el efectivo, los movimientos y las deudas.</div>

        <div class="grid grid-tiles">
          <StatTile label="Fondo inicial" :value="biz.money(detail.report.cash.opening)" />
          <StatTile label="Ventas" :value="biz.money(detail.report.cash.sales_total)" :hint="Object.entries(detail.report.cash.sales_by_method || {}).map(([m, v]) => `${PAY_METHODS[m] || m}: ${biz.money(v.total)}`).join(' · ') || 'Sin ventas'" />
          <StatTile label="Entradas / salidas" :value="`${biz.money(detail.report.cash.cash_in)} / ${biz.money(detail.report.cash.cash_out)}`" />
          <StatTile label="Esperado / contado" :value="`${biz.money(detail.report.cash.expected)} / ${biz.money(detail.report.cash.counted)}`" />
        </div>
        <div class="diff" :class="detail.report.cash.difference === 0 ? 'ok' : detail.report.cash.difference > 0 ? 'info' : 'bad'">
          Efectivo: diferencia <strong>{{ detail.report.cash.difference > 0 ? '+' : '' }}{{ biz.money(detail.report.cash.difference) }}</strong>
          {{ detail.report.cash.difference === 0 ? '✔ Cuadra' : detail.report.cash.difference > 0 ? '(sobrante)' : '(faltante)' }}
        </div>

        <div v-if="detail.report.movements?.length">
          <strong>Entradas y salidas de efectivo</strong>
          <div class="table-wrap" style="margin-top: .4rem">
            <table class="table small">
              <thead><tr><th>Hora</th><th>Motivo</th><th>Quién</th><th class="num">Monto</th></tr></thead>
              <tbody>
                <tr v-for="m in detail.report.movements" :key="m.id">
                  <td>{{ fmt(m.created_at) }}</td><td>{{ m.reason || '—' }}</td><td>{{ m.user_name || '—' }}</td>
                  <td class="num" :style="{ color: m.type === 'in' ? 'var(--ok)' : 'var(--danger)' }">{{ m.type === 'in' ? '+' : '−' }}{{ biz.money(m.amount) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <div v-if="detailOrders.length" class="small">
          <strong>Órdenes abiertas al cerrar:</strong>
          <ul style="margin: .3rem 0 0 1.2rem; padding: 0"><li v-for="x in detailOrders" :key="x">{{ x }}</li></ul>
        </div>

        <div v-if="detail.orders?.length">
          <strong>Órdenes cerradas en el turno</strong>
          <span class="muted small"> · cobradas en esta caja y anuladas mientras estuvo abierta</span>
          <div class="table-wrap" style="margin-top: .4rem">
            <table class="table small">
              <thead><tr><th>Orden</th><th>Estado</th><th>Hora</th><th class="num">Total</th><th /></tr></thead>
              <tbody>
                <tr v-for="o in detail.orders" :key="o.id">
                  <td><strong>#{{ o.code }}</strong><div class="muted small">{{ o.tab_name || ORDER_TYPES[o.type] || o.type }}</div></td>
                  <td>
                    <span v-if="o.status === 'paid'" class="badge ok">Cobrada · {{ PAY_METHODS[o.payment_method] || o.payment_method }}</span>
                    <template v-else><span class="badge danger">Anulada</span><div v-if="o.cancel_reason" class="muted small">{{ o.cancel_reason }}</div></template>
                  </td>
                  <td>{{ fmt(o.paid_at || o.cancelled_at) }}</td>
                  <td class="num">{{ biz.money(o.total) }}</td>
                  <td class="num"><button class="btn sm ghost" title="Historial de la orden (ediciones, cocina, anulación, cobro)" @click="historyOf = o.id">🕘 Historial</button></td>
                </tr>
              </tbody>
            </table>
          </div>
        </div>

        <div v-if="detail.report.findings?.length">
          <strong>Órdenes sin marchar (revisión del administrador)</strong>
          <div class="table-wrap" style="margin-top: .4rem">
            <table class="table small">
              <thead><tr><th>Orden</th><th>Responsable</th><th>Explicación</th><th class="num">Valor</th></tr></thead>
              <tbody>
                <tr v-for="f in detail.report.findings" :key="f.id"><td><button v-if="f.order_id" class="btn sm ghost" title="Historial de la orden" @click="historyOf = f.order_id">🕘 #{{ f.code || f.order_id }}</button><template v-else>#{{ f.code }}</template></td><td>{{ f.user_name }}</td><td>{{ f.explanation }}</td><td class="num">{{ biz.money(f.amount) }}</td></tr>
              </tbody>
            </table>
          </div>
        </div>

        <div v-if="detail.report.skip_count" class="diff info small">Cierre sin conteo de inventario.</div>
        <div v-else-if="detail.report.reconciliation?.length">
          <strong>Conciliación de inventario</strong>
          <span v-if="detail.report.return_days" class="muted small"> · plazo de devolución: {{ detail.report.return_days }} día(s)</span>
          <div style="margin-top: .4rem"><CloseReconciliation :rows="detail.report.reconciliation" /></div>
        </div>
        <div v-else-if="!detail.report.legacy" class="muted small">Sin movimientos ni diferencias de inventario en el turno.</div>

        <div v-if="detail.report.debts?.length">
          <strong>Deudas generadas</strong>
          <div class="table-wrap" style="margin-top: .4rem">
            <table class="table small">
              <thead><tr><th>Concepto</th><th>Trabajador</th><th class="num">Monto</th></tr></thead>
              <tbody>
                <tr v-for="d in detail.report.debts" :key="d.id"><td>{{ d.concept }}</td><td>{{ d.user_name }}</td><td class="num">{{ biz.money(d.amount) }}</td></tr>
              </tbody>
            </table>
          </div>
        </div>
      </div>
      <template #footer><button class="btn primary" @click="detail = null">Cerrar</button></template>
    </Modal>
    <OrderHistory v-if="isAdmin" :open="!!historyOf" :order-id="historyOf" @close="historyOf = null" />
  </div>
</template>

<script setup>
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue'
import { useBusiness } from '../stores/business'
import api, { attempt } from '../api'
import { ORDER_TYPES, PAY_METHODS } from '../modules'
import StatTile from '../components/StatTile.vue'
import Modal from '../components/Modal.vue'
import CloseReconciliation from '../components/CloseReconciliation.vue'
import OrderHistory from '../components/OrderHistory.vue'

const biz = useBusiness()
const s = ref(null)
const loaded = ref(false)
const history = ref([])
const opening = ref(0)
const closing = ref(null)
const notes = ref('')
const responsible = ref('')
const members = ref([])
const isAdmin = computed(() => biz.can('owner', 'admin'))
const historyOf = ref(null) // order whose history is open (owner / admin)
const mv = reactive({ type: 'out', amount: null, reason: '' })
const cashSettings = ref({ out_admin_only: false })
// only the owner/admin may take cash out when the business says so; a worker must always say why
const outBlocked = computed(() => !isAdmin.value && cashSettings.value.out_admin_only)
const reasonRequired = computed(() => mv.type === 'in' || !isAdmin.value)
watch(outBlocked, (blocked) => { if (blocked) mv.type = 'in' }, { immediate: true })

const fmt = (d) => (d ? new Date(d).toLocaleString('es', { dateStyle: 'short', timeStyle: 'short' }) : '—')
const diff = computed(() => Math.round(((closing.value || 0) - (s.value?.expected_cash || 0)) * 100) / 100)

async function load() {
  const [c, h] = await Promise.all([biz.get('cash/current'), isAdmin.value ? biz.get('cash/closes') : Promise.resolve([])])
  s.value = c.session
  if (c.settings) cashSettings.value = c.settings
  history.value = h
  loaded.value = true
}
async function open() {
  const r = await attempt(() => biz.post('cash/open', { opening_amount: opening.value }), 'Caja abierta')
  if (r) s.value = r.session
}
async function move() {
  if (mv.type === 'out' && outBlocked.value) return
  const r = await attempt(() => biz.post('cash/movement', { ...mv, reason: mv.reason.trim() || null }), 'Movimiento registrado')
  if (r) { s.value = r.session; mv.amount = null; mv.reason = '' }
}
const hasClosing = computed(() => closing.value !== null && closing.value !== '' && !Number.isNaN(Number(closing.value)))
const isNum = (v) => v !== '' && v !== null && v !== undefined && !Number.isNaN(Number(v))

// Cierre de turno
const sheet = ref(null)
const showClose = ref(false)
const loadingSheet = ref(false)
const submitting = ref(false)
const counts = reactive({})
const explanations = reactive({})
const carry = ref([])
const consequences = ref(false)
const skipCount = ref(false)
const returnDays = ref(3)
const filter = ref('')
const result = ref(null)
const usedReturnDays = ref(3)

// Conteo con catálogos grandes: por categoría, búsqueda, lector de código de barras y progreso guardado en el navegador
const catFilter = ref('all')
const onlyMissing = ref(false)
const scanCode = ref('')
const scanAdds = ref(true)
const scanMsg = ref(null)
const scanInput = ref(null)
const flashId = ref(null)
const draftSavedAt = ref(null)
const catKey = (p) => (p.category_id ? String(p.category_id) : 'none')
const groups = computed(() => {
  if (!sheet.value) return []
  const names = Object.fromEntries((sheet.value.categories || []).map((c) => [String(c.id), c.name]))
  const order = (sheet.value.categories || []).map((c) => String(c.id))
  const map = new Map()
  for (const p of sheet.value.products) {
    const k = catKey(p)
    if (!map.has(k)) map.set(k, { key: k, name: names[k] || 'Sin categoría', products: [], total: 0, done: 0 })
    const g = map.get(k)
    g.products.push(p)
    g.total++
    if (isNum(counts[p.id])) g.done++
  }
  const rank = (k) => (k === 'none' ? Infinity : order.indexOf(k) === -1 ? order.length : order.indexOf(k))
  return [...map.values()].sort((a, b) => rank(a.key) - rank(b.key))
})
const visibleGroups = computed(() => {
  const q = filter.value.trim().toLowerCase()
  return groups.value
    .filter((g) => catFilter.value === 'all' || g.key === catFilter.value)
    .map((g) => ({
      ...g,
      items: g.products.filter((p) => (!q || p.name.toLowerCase().includes(q) || (p.barcode || '').toLowerCase().includes(q)) && (!onlyMissing.value || !isNum(counts[p.id]))),
    }))
    .filter((g) => g.items.length)
})
const visibleProducts = computed(() => visibleGroups.value.flatMap((g) => g.items))

/** Lector: busca por código de barras; si no, por nombre exacto o por una única coincidencia parcial. */
async function scan() {
  const code = scanCode.value.trim()
  if (!code || !sheet.value) return
  const list = sheet.value.products
  const low = code.toLowerCase()
  let p = list.find((x) => x.barcode && String(x.barcode).toLowerCase() === low) || list.find((x) => x.name.toLowerCase() === low)
  if (!p) {
    const partial = list.filter((x) => x.name.toLowerCase().includes(low))
    if (partial.length === 1) p = partial[0]
    else {
      scanMsg.value = { ok: false, text: partial.length ? `"${code}" coincide con ${partial.length} productos: escribe más o búscalo en la lista.` : `No hay un producto contable con el código "${code}".` }
      scanCode.value = ''
      return
    }
  }
  if (scanAdds.value) counts[p.id] = Math.round(((isNum(counts[p.id]) ? Number(counts[p.id]) : 0) + 1) * 1000) / 1000
  scanMsg.value = { ok: true, text: scanAdds.value ? `${p.name}: ${counts[p.id]} ${p.unit || ''}` : `${p.name}: escribe la cantidad contada` }
  scanCode.value = ''
  if (catFilter.value !== 'all' && catFilter.value !== catKey(p)) catFilter.value = catKey(p)
  if (filter.value) filter.value = ''
  if (onlyMissing.value && scanAdds.value) onlyMissing.value = false
  flashId.value = p.id
  setTimeout(() => { if (flashId.value === p.id) flashId.value = null }, 1200)
  await nextTick()
  const input = document.getElementById(`count-${p.id}`)
  input?.scrollIntoView({ block: 'nearest' })
  if (scanAdds.value) scanInput.value?.focus()
  else input?.focus()
}

const draftKey = () => (s.value ? `gp:cash-count:${biz.slug}:${s.value.id}` : null)
function saveDraft() {
  const key = draftKey()
  if (!key || !sheet.value) return
  const filled = Object.fromEntries(Object.entries(counts).filter(([, v]) => isNum(v)))
  const ex = Object.fromEntries(Object.entries(explanations).filter(([, v]) => String(v || '').trim()))
  try {
    if (!Object.keys(filled).length && !Object.keys(ex).length) { localStorage.removeItem(key); draftSavedAt.value = null; return }
    localStorage.setItem(key, JSON.stringify({ counts: filled, explanations: ex, at: Date.now() }))
    draftSavedAt.value = Date.now()
  } catch { /* storage full or disabled: the count just is not kept */ }
}
function loadDraft() {
  const key = draftKey()
  if (!key) return null
  try { return JSON.parse(localStorage.getItem(key) || 'null') } catch { return null }
}
function clearDraft() {
  const key = draftKey()
  if (key) try { localStorage.removeItem(key) } catch { /* ignore */ }
  draftSavedAt.value = null
}
function resetCount() {
  if (!confirm('¿Borrar todo lo contado hasta ahora?')) return
  sheet.value.products.forEach((p) => { counts[p.id] = '' })
  saveDraft()
}
let draftTimer = null
watch([counts, explanations], () => {
  if (!showClose.value) return
  clearTimeout(draftTimer)
  draftTimer = setTimeout(saveDraft, 300)
}, { deep: true })
const countedN = computed(() => (sheet.value?.products || []).filter((p) => isNum(counts[p.id])).length)
const uncounted = computed(() => (sheet.value?.products.length || 0) - countedN.value)
const unexplained = computed(() => (sheet.value?.orders || []).filter((o) => o.kind === 'unfired' && !String(explanations[o.id] || '').trim()).length)
const blocker = computed(() => {
  if (!sheet.value) return 'Cargando…'
  if (!hasClosing.value) return 'Falta contar el efectivo'
  if (sheet.value.orders.length && !consequences.value) return 'Confirma que entiendes las consecuencias'
  if (unexplained.value) return `Falta explicar ${unexplained.value} orden(es) sin marchar`
  if (!skipCount.value && uncounted.value) return `${uncounted.value} producto(s) sin contar`
  if (isAdmin.value && !skipCount.value && !(returnDays.value >= 1 && returnDays.value <= 60)) return 'El plazo debe estar entre 1 y 60 días'
  return ''
})

function orderLabel(o) {
  const t = { counter: 'Mostrador', table: 'Mesa', tab: 'Cuenta', delivery: 'Para llevar' }[o.type] || o.type
  return [o.table ? `Mesa ${o.table}` : t, o.tab_name, o.customer && `Cliente: ${o.customer}`].filter(Boolean).join(' · ')
}

async function startClose() {
  if (!hasClosing.value) return
  loadingSheet.value = true
  const r = await attempt(() => biz.get('cash/close-sheet'))
  loadingSheet.value = false
  if (!r) return
  sheet.value = r
  Object.keys(counts).forEach((k) => delete counts[k])
  Object.keys(explanations).forEach((k) => delete explanations[k])
  r.products.forEach((p) => { counts[p.id] = '' })
  // progreso guardado en este navegador (misma caja, mismo negocio)
  const draft = loadDraft()
  if (draft) {
    r.products.forEach((p) => { if (isNum(draft.counts?.[p.id])) counts[p.id] = Number(draft.counts[p.id]) })
    r.orders.forEach((o) => { if (draft.explanations?.[o.id]) explanations[o.id] = draft.explanations[o.id] })
    draftSavedAt.value = draft.at || null
  } else draftSavedAt.value = null
  carry.value = []
  consequences.value = false
  skipCount.value = false
  filter.value = ''
  catFilter.value = 'all'
  onlyMissing.value = false
  scanCode.value = ''
  scanMsg.value = null
  returnDays.value = r.default_return_days || 3
  showClose.value = true
}

async function submitClose() {
  if (blocker.value) return
  const body = { closing_amount: closing.value, notes: notes.value }
  if (isAdmin.value && responsible.value) body.responsible_user_id = responsible.value
  if (sheet.value.orders.length) {
    body.force = true
    const ex = {}
    sheet.value.orders.filter((o) => o.kind === 'unfired').forEach((o) => { ex[o.id] = String(explanations[o.id]).trim() })
    body.explanations = ex
    if (isAdmin.value && carry.value.length) body.carry_orders = carry.value
  }
  if (isAdmin.value && skipCount.value) body.skip_count = true
  else body.counts = sheet.value.products.map((p) => ({ product_id: p.id, counted: Number(counts[p.id]) }))
  if (isAdmin.value) body.return_days = Number(returnDays.value)
  submitting.value = true
  const res = await attempt(() => biz.post('cash/close', body))
  submitting.value = false
  if (!res) return
  usedReturnDays.value = body.return_days || sheet.value.default_return_days || 3
  clearDraft()
  showClose.value = false
  sheet.value = null
  closing.value = null
  notes.value = ''
  responsible.value = ''
  result.value = res
  load()
}

const cashDiff = computed(() => Number(result.value?.session?.difference) || 0)
const shortages = computed(() => (result.value?.reconciliation || []).some((r) => r.counted != null && r.difference < 0))
const dueText = computed(() => {
  const d = new Date()
  d.setDate(d.getDate() + usedReturnDays.value)
  return d.toLocaleDateString('es', { dateStyle: 'medium' })
})
const allDebts = computed(() => {
  const ds = [...(result.value?.debts || [])]
  const cd = result.value?.debt
  if (cd && !ds.some((d) => d.id === cd.id)) ds.unshift(cd)
  return ds
})
function summarizeOrders(o = {}) {
  const cnt = (x) => (Array.isArray(x) ? x.length : Number(x) || 0)
  return [
    cnt(o.carried) && `${cnt(o.carried)} dejada(s) para el siguiente turno`,
    cnt(o.charged) && `${cnt(o.charged)} marchada(s) sin cobrar, cargada(s) como deuda al responsable`,
    cnt(o.unfired) && `${cnt(o.unfired)} sin marchar, pendiente(s) de revisión`,
  ].filter(Boolean)
}
const orderSummary = computed(() => summarizeOrders(result.value?.orders || {}))

// Historial de cierres (dueño / administrador)
const detail = ref(null)
const detailOrders = computed(() => summarizeOrders(detail.value?.report?.orders || {}))
async function openDetail(h) {
  const r = await attempt(() => biz.get(`cash/closes/${h.id}`))
  if (r) detail.value = r
}

onMounted(() => {
  load()
  if (isAdmin.value) api.get(`/businesses/${biz.slug}/members`).then((r) => { members.value = r.data }).catch(() => {})
})
</script>

<style scoped>
.openbox { max-width: 520px; }
.diff { padding: .6rem; border-radius: 8px; }
.dim { opacity: .5; }
input.missing { border-color: var(--danger, #dc2626); }
.chips { display: flex; flex-wrap: wrap; gap: .4rem; margin-bottom: .6rem; }
.chip { border: 1px solid var(--border, #e2e8f0); background: transparent; border-radius: 999px; padding: .25rem .7rem; font-size: .85rem; cursor: pointer; }
.chip.active { border-color: var(--primary, #2563eb); background: #dbeafe; }
.chip.done { border-color: var(--ok, #16a34a); }
.group-row td { background: var(--bg-soft, #f8fafc); }
tr.flash td { background: #fef9c3; transition: background .3s; }
.scan-bad { color: var(--danger, #dc2626); }
.diff.ok { background: #dcfce7; } .diff.info { background: #dbeafe; } .diff.bad { background: #fee2e2; }
</style>
