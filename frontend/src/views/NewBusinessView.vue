<template>
  <div class="page wizard">
    <div class="row">
      <RouterLink to="/" class="btn ghost sm">← Mis negocios</RouterLink>
    </div>
    <h1>Crear un nuevo negocio</h1>
    <ol class="steps small">
      <li :class="{ on: step >= 1 }">1. Tipo de servicio</li>
      <li :class="{ on: step >= 2 }">2. Datos</li>
      <li :class="{ on: step >= 3 }">3. Despliegue</li>
    </ol>

    <section v-if="step === 1">
      <p class="muted">Elige qué tipo de negocio vas a administrar. Cada tipo despliega su propia base de datos con los módulos que necesita.</p>
      <div class="grid types">
        <button v-for="t in types" :key="t.key" class="card type" :class="{ sel: form.type === t.key }"
                :style="{ '--c': t.color }" @click="form.type = t.key; step = 2">
          <div class="icon">{{ t.icon }}</div>
          <h2>{{ t.label }}</h2>
          <p class="small muted">{{ t.description }}</p>
          <div class="mods">
            <span v-for="m in t.modules" :key="m" class="badge">{{ MODULE_LABELS[m] || m }}</span>
          </div>
        </button>
      </div>
    </section>

    <section v-else-if="step === 2" class="card form" :style="{ '--accent': selected?.color }">
      <div class="row"><span class="icon">{{ selected?.icon }}</span><h2>{{ selected?.label }}</h2></div>
      <form class="grid" @submit.prevent="create">
        <label class="field">Nombre del negocio<input v-model="form.name" required maxlength="120" placeholder="Ej. Café La Esquina" /></label>
        <label class="field">Moneda
          <select v-model="form.currency">
            <option v-for="c in currencies" :key="c" :value="c">{{ c }}</option>
          </select>
        </label>
        <label class="check"><input v-model="form.demo_data" type="checkbox" /> Cargar productos de ejemplo{{ selected?.modules.includes('tables') ? ' y mesas' : '' }}</label>
        <div class="row">
          <button type="button" class="btn" @click="step = 1">← Cambiar tipo</button>
          <span class="spacer" />
          <button class="btn primary lg">Crear y desplegar</button>
        </div>
      </form>
    </section>

    <section v-else class="card deploy" :style="{ '--accent': selected?.color }">
      <div class="icon big">{{ selected?.icon }}</div>
      <template v-if="!failed">
        <h2>Desplegando “{{ form.name }}”…</h2>
        <ul class="log">
          <li v-for="(l, i) in logLines" :key="i" :class="{ done: i < logStep }">{{ i < logStep ? '✔' : '…' }} {{ l }}</li>
        </ul>
      </template>
      <template v-else>
        <h2>No se pudo crear el negocio</h2>
        <p class="muted">{{ failed }}</p>
        <button class="btn" @click="step = 2; failed = ''">Volver</button>
      </template>
    </section>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import api, { errorMessage } from '../api'
import { MODULE_LABELS } from '../modules'

const router = useRouter()
const types = ref([])
const step = ref(1)
const failed = ref('')
const logStep = ref(0)
const currencies = ['USD', 'EUR', 'MXN', 'COP', 'CUP', 'ARS', 'PEN', 'CLP', 'DOP', 'GTQ', 'VES', 'BOB']
const form = reactive({ type: '', name: '', currency: 'USD', demo_data: true })
const selected = computed(() => types.value.find((t) => t.key === form.type))
const logLines = computed(() => [
  'Registrando negocio',
  'Creando base de datos dedicada',
  `Instalando módulos: ${(selected.value?.modules || []).map((m) => MODULE_LABELS[m] || m).join(', ')}`,
  form.demo_data ? 'Cargando datos de ejemplo' : 'Configurando ajustes iniciales',
  'Listo',
])

onMounted(async () => { types.value = (await api.get('/business-types')).data })

async function create() {
  step.value = 3
  logStep.value = 0
  const timer = setInterval(() => { if (logStep.value < logLines.value.length - 1) logStep.value++ }, 450)
  try {
    const { data } = await api.post('/businesses', form)
    clearInterval(timer)
    logStep.value = logLines.value.length
    setTimeout(() => router.push(`/b/${data.slug}`), 600)
  } catch (e) {
    clearInterval(timer)
    failed.value = errorMessage(e)
  }
}
</script>

<style scoped>
.wizard { margin: 0 auto; max-width: 1100px; }
.steps { display: flex; flex-wrap: wrap; gap: 1.2rem; list-style: none; padding: 0; color: var(--text-2); }
.steps .on { color: var(--text); font-weight: 600; }
.types { grid-template-columns: repeat(auto-fill, minmax(min(100%, 250px), 1fr)); }
.type { text-align: left; cursor: pointer; font: inherit; border-top: 5px solid var(--c); transition: transform .15s, box-shadow .15s; }
.type:hover { transform: translateY(-3px); box-shadow: 0 8px 20px rgb(15 23 42 / .12); }
.type.sel { outline: 2px solid var(--c); }
.icon { font-size: 2.2rem; }
.icon.big { font-size: 3.5rem; }
.mods { display: flex; flex-wrap: wrap; gap: .3rem; }
.form { max-width: 560px; }
.deploy { max-width: 560px; text-align: center; }
.log { list-style: none; padding: 0; text-align: left; display: inline-block; }
.log li { padding: .25rem 0; color: var(--text-2); }
.log li.done { color: var(--ok); }
</style>
