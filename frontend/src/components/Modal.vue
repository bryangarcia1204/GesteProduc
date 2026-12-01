<template>
  <Teleport to="body">
    <div v-if="open" class="backdrop" @mousedown.self="$emit('close')">
      <div class="modal card" :style="{ maxWidth: width }" role="dialog" aria-modal="true">
        <div class="row head">
          <h2>{{ title }}</h2>
          <span class="spacer" />
          <button class="btn ghost sm" aria-label="Cerrar" @click="$emit('close')">✕</button>
        </div>
        <slot />
        <div v-if="$slots.footer" class="row foot"><span class="spacer" /><slot name="footer" /></div>
      </div>
    </div>
  </Teleport>
</template>

<script setup>
import { onMounted, onBeforeUnmount } from 'vue'
defineProps({ open: Boolean, title: String, width: { type: String, default: '520px' } })
const emit = defineEmits(['close'])
const onKey = (e) => e.key === 'Escape' && emit('close')
onMounted(() => window.addEventListener('keydown', onKey))
onBeforeUnmount(() => window.removeEventListener('keydown', onKey))
</script>

<style scoped>
.backdrop { position: fixed; inset: 0; background: rgb(15 23 42 / .45); display: grid; place-items: center; z-index: 900; padding: 1rem; }
.modal { width: 100%; max-height: 92vh; overflow: auto; }
.head h2 { margin: 0; }
.head { margin-bottom: 1rem; }
.foot { margin-top: 1.2rem; }
</style>
