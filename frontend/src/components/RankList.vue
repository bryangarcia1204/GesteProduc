<template>
  <!-- Ranked horizontal bars: single hue, value text in text ink, name direct-labelled. -->
  <div>
    <h3 v-if="title">{{ title }}</h3>
    <div v-if="!items.length" class="empty small">Sin datos todavía</div>
    <div v-for="(it, i) in items" :key="i" class="rank" :title="`${it.label}: ${format(it.value)}${it.extra ? ' · ' + it.extra : ''}`">
      <div class="row top">
        <span class="name">{{ it.label }}</span>
        <span class="spacer" />
        <span v-if="it.extra" class="small muted">{{ it.extra }}</span>
        <strong class="num">{{ format(it.value) }}</strong>
      </div>
      <div class="track"><div class="fill" :style="{ width: (it.value / max) * 100 + '%' }" /></div>
    </div>
  </div>
</template>

<script setup>
import { computed } from 'vue'
const props = defineProps({
  title: String,
  items: { type: Array, default: () => [] }, // [{label, value, extra?}]
  format: { type: Function, default: (v) => v },
})
const max = computed(() => Math.max(1, ...props.items.map((i) => i.value)))
</script>

<style scoped>
.rank { margin-bottom: .7rem; }
.top { gap: .5rem; flex-wrap: nowrap; font-size: .9rem; }
.name { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
.track { height: 8px; margin-top: .3rem; }
.fill { height: 100%; background: var(--series-1); border-radius: 0 4px 4px 0; min-width: 2px; }
</style>
