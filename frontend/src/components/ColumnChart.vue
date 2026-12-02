<template>
  <!-- Single-series column chart: one hue, no legend (the title names it), hover tooltip, table fallback. -->
  <div class="chart">
    <div class="row">
      <h3>{{ title }}</h3>
      <span class="spacer" />
      <button class="btn ghost sm" @click="showTable = !showTable">{{ showTable ? 'Ver gráfico' : 'Ver tabla' }}</button>
    </div>
    <div v-if="!showTable" class="plot" :style="{ height: height + 'px' }" @mouseleave="hover = null">
      <div class="axis-max small muted">{{ format(max) }}</div>
      <div class="grid-line" />
      <div class="cols" role="img" :aria-label="title">
        <div
          v-for="(d, i) in data" :key="i" class="slot"
          :class="{ dim: hover !== null && hover !== i }"
          tabindex="0"
          @mouseenter="hover = i" @focus="hover = i" @blur="hover = null"
        >
          <div class="bar" :style="{ height: (d.value / max) * 100 + '%' }" />
          <div v-if="hover === i" class="tip">
            <strong>{{ d.label }}</strong><br />{{ format(d.value) }}<span v-if="d.extra"><br />{{ d.extra }}</span>
          </div>
        </div>
      </div>
      <div class="labels">
        <span v-for="(d, i) in data" :key="i" class="small muted">{{ i % labelEvery === 0 ? d.short ?? d.label : '' }}</span>
      </div>
    </div>
    <div v-else class="table-wrap"><table class="table small">
      <thead><tr><th>{{ labelHeader }}</th><th class="num">Valor</th></tr></thead>
      <tbody><tr v-for="(d, i) in data" :key="i"><td>{{ d.label }}</td><td class="num">{{ format(d.value) }}</td></tr></tbody>
    </table></div>
  </div>
</template>

<script setup>
import { computed, ref } from 'vue'
const props = defineProps({
  title: String,
  data: { type: Array, default: () => [] }, // [{label, short?, value, extra?}]
  format: { type: Function, default: (v) => v },
  height: { type: Number, default: 200 },
  labelHeader: { type: String, default: 'Periodo' },
})
const hover = ref(null)
const showTable = ref(false)
const max = computed(() => Math.max(1, ...props.data.map((d) => d.value)))
const labelEvery = computed(() => Math.max(1, Math.ceil(props.data.length / 12)))
</script>

<style scoped>
.plot { position: relative; display: flex; flex-direction: column; padding-top: 1.2rem; }
.axis-max { position: absolute; top: 0; left: 0; }
.grid-line { position: absolute; top: 1.2rem; left: 0; right: 0; border-top: 1px dashed var(--border); }
.cols { flex: 1; display: flex; align-items: flex-end; gap: 2px; border-bottom: 1px solid #cbd5e1; }
.slot { flex: 1; height: 100%; display: flex; align-items: flex-end; justify-content: center; position: relative; cursor: default; outline: none; }
.bar { width: 100%; max-width: 24px; min-height: 1px; background: var(--series-1); border-radius: 4px 4px 0 0; transition: opacity .15s; }
.slot.dim .bar { opacity: .45; }
.tip { position: absolute; bottom: calc(100% + 6px); left: 50%; transform: translateX(-50%); background: #0f172a; color: #fff; padding: .4rem .6rem; border-radius: 6px; font-size: .8rem; white-space: nowrap; z-index: 5; pointer-events: none; }
.slot:first-child .tip { left: 0; transform: none; }
.slot:last-child .tip { left: auto; right: 0; transform: none; }
.labels { display: flex; gap: 2px; margin-top: .3rem; }
.labels span { flex: 1; text-align: center; overflow: hidden; white-space: nowrap; }
</style>
