<template>
  <div class="public">
    <div v-if="error" class="state">
      <div class="big">🏪</div>
      <h1>{{ error }}</h1>
      <p class="small"><RouterLink :to="businessLoginPath(slug)">Acceso de trabajadores</RouterLink></p>
    </div>
    <div v-else-if="!data" class="state">Cargando…</div>
    <PublicSite v-else :site="data.site" :categories="data.categories" :business="data.business" />

    <RouterLink :to="businessLoginPath(slug)" class="staff-link" title="Acceso de trabajadores">🔑 Trabajadores</RouterLink>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useRoute } from 'vue-router'
import api, { errorMessage } from '../api'
import PublicSite from '../components/PublicSite.vue'
import { businessLoginPath } from '../portal'

const props = defineProps({ slug: { type: String, default: null } })
const route = useRoute()
const slug = computed(() => props.slug || route.params.pslug)
const data = ref(null)
const error = ref('')
let timer

/** The page follows the catalog: it refreshes itself every minute. */
async function load() {
  try {
    data.value = (await api.get(`/public/${slug.value}`)).data
    error.value = ''
    document.title = data.value.site.title || data.value.business.name
  } catch (e) {
    if (!data.value) error.value = e?.response?.status === 404 ? 'Esta página aún no está disponible' : errorMessage(e)
  }
}

onMounted(() => {
  load()
  timer = setInterval(load, 60_000)
})
onBeforeUnmount(() => clearInterval(timer))
</script>

<style scoped>
.public { min-height: 100vh; }
.state { min-height: 100vh; display: grid; place-content: center; text-align: center; color: var(--text-2); padding: 1rem; }
.big { font-size: 3rem; }
.staff-link {
  position: fixed; right: .9rem; bottom: .9rem; z-index: 20; font-size: .8rem; text-decoration: none;
  padding: .45rem .8rem; border-radius: 999px; background: rgb(15 23 42 / .75); color: #fff; backdrop-filter: blur(6px);
}
.staff-link:hover { background: rgb(15 23 42 / .9); }
</style>
