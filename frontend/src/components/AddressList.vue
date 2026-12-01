<template>
  <ul class="addr">
    <li v-for="e in entries" :key="e.url">
      <span class="k">{{ e.label }}</span>
      <a :href="e.url" target="_blank" rel="noopener">{{ strip(e.url) }}</a>
      <button class="btn sm ghost" title="Copiar" @click="copy(e.url)">📋</button>
    </li>
  </ul>
  <p class="small muted hint">Ahí está la página pública; los trabajadores entran en esa misma dirección + <code>/acceso</code>.</p>
  <p v-if="portal.port_url" class="small muted hint">
    En la red local, tus trabajadores entran con la IP de este equipo y el puerto {{ portal.port }} (ej. <code>http://192.168.1.10:{{ portal.port }}</code>).
  </p>
</template>

<script setup>
import { computed } from 'vue'
import { toast } from '../composables/toast'

const props = defineProps({ portal: { type: Object, required: true } })
const entries = computed(() => {
  const p = props.portal
  const list = [
    ['Dominio propio', p.custom_url],
    ['Subdominio', p.subdomain_url],
    ['Dirección', p.path_url],
    ['Puerto local', p.port_url],
  ]
  return list.filter(([, url]) => url).map(([label, url]) => ({ label, url }))
})
const strip = (u) => (u || '').replace(/^https?:\/\//, '')
async function copy(text) {
  try {
    await navigator.clipboard.writeText(text)
    toast('Dirección copiada', 'ok')
  } catch {
    prompt('Copia la dirección:', text)
  }
}
</script>

<style scoped>
.addr { list-style: none; padding: 0; margin: 0; display: grid; gap: .3rem; }
.addr li { display: flex; align-items: center; gap: .5rem; font-size: .9rem; min-width: 0; }
.k { flex: 0 0 105px; color: var(--text-2); font-size: .8rem; }
.addr a { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; font-weight: 500; }
.hint { margin: .4rem 0 0; }
</style>
