<template>
  <div class="card stat">
    <div class="label">{{ label }}</div>
    <div class="value" :style="tone ? { color: `var(--${tone})` } : null">{{ value }}</div>
    <div v-if="hint" class="hint">{{ hint }}</div>
  </div>
</template>

<script setup>
defineProps({ label: String, value: [String, Number], hint: String, tone: String })
</script>
