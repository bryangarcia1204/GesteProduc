<template>
  <!-- Acceso de trabajadores en la dirección propia del negocio -->
  <div v-if="bizMode" class="auth" :style="{ '--accent': biz.type_info?.color }">
    <div v-if="notFound" class="card box"><h1>Negocio no encontrado</h1><p class="muted">Revisa la dirección que te dieron.</p></div>
    <form v-else-if="biz.slug" class="card box" @submit.prevent="submit">
      <div class="biz-head">
        <span class="icon">{{ biz.type_info?.icon }}</span>
        <div>
          <div class="brand">{{ biz.name }}</div>
          <div class="small muted">{{ biz.type_info?.label }}</div>
        </div>
      </div>
      <h1>Acceso de trabajadores</h1>
      <div class="grid">
        <label class="field">Usuario<input v-model.trim="form.login" required autocomplete="username" placeholder="Tu usuario (o correo si eres el dueño)" /></label>
        <label class="field">Contraseña<input v-model="form.password" type="password" required autocomplete="current-password" /></label>
        <p v-if="error" class="error">{{ error }}</p>
        <button class="btn primary lg block" :disabled="loading">{{ loading ? 'Entrando…' : 'Entrar' }}</button>
      </div>
      <p class="small center muted">Tu usuario te lo da el encargado del negocio.</p>
      <p class="small center"><RouterLink :to="publicPath(biz.slug)">← Ver la página del negocio</RouterLink></p>
    </form>
  </div>

  <!-- Plataforma GesteProduc: cuentas de dueños -->
  <div v-else class="auth main">
    <section class="pitch">
      <div class="brand xl">🏪 GesteProduc</div>
      <p class="lead">Crea y administra tus negocios desde un solo lugar.</p>
      <ul>
        <li>☕🍽️🥘🍸🛒 Un sistema a la medida para cafetería, restaurante, cantina, bar o tienda, con tus datos en una base de datos propia.</li>
        <li>🌐 Una página pública con tu carta o catálogo, que se actualiza sola con tu inventario.</li>
        <li>🔑 Una dirección propia por negocio donde entran tus trabajadores.</li>
        <li>🔔 Avisos de stock bajo, cajas abiertas y reservaciones de todos tus negocios.</li>
      </ul>
    </section>
    <form class="card box" @submit.prevent="submit">
      <h1>{{ isRegister ? 'Crea tu cuenta de dueño' : 'Iniciar sesión' }}</h1>
      <p v-if="route.query.staff" class="notice small">
        Las cuentas de trabajador no entran aquí. Usa la dirección de tu negocio (te la da tu encargado).
      </p>
      <div class="grid">
        <label v-if="isRegister" class="field">Nombre<input v-model="form.name" required autocomplete="name" /></label>
        <label class="field">Correo<input v-model="form.email" type="email" required autocomplete="email" /></label>
        <label class="field">Contraseña<input v-model="form.password" type="password" required minlength="8" :autocomplete="isRegister ? 'new-password' : 'current-password'" /></label>
        <label v-if="isRegister" class="field">Repetir contraseña<input v-model="form.password_confirmation" type="password" required minlength="8" autocomplete="new-password" /></label>
        <p v-if="error" class="error">{{ error }}</p>
        <button class="btn primary lg block" :disabled="loading">{{ loading ? 'Procesando…' : isRegister ? 'Registrarme' : 'Entrar' }}</button>
      </div>
      <p class="small center">
        <RouterLink v-if="isRegister" to="/login">¿Ya tienes cuenta? Inicia sesión</RouterLink>
        <RouterLink v-else to="/registro">¿Tienes un negocio? Crea tu cuenta gratis</RouterLink>
      </p>
      <p v-if="!isRegister" class="small center muted">¿Eres trabajador? Entra por la dirección de tu negocio.</p>
    </form>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuth } from '../stores/auth'
import api, { errorMessage } from '../api'
import { portal, isBusinessPortal, publicPath } from '../portal'

const route = useRoute()
const router = useRouter()
const auth = useAuth()
// staff sign-in: at the business' own address (/acceso) or at /n/{slug}/acceso
const bizMode = computed(() => isBusinessPortal() || !!route.meta.bizLogin)
const pathBiz = ref(null)
const notFound = ref(false)
const biz = computed(() => portal.business || pathBiz.value || {})

onMounted(async () => {
  if (!isBusinessPortal() && route.meta.bizLogin) {
    try {
      pathBiz.value = (await api.get('/portal/resolve', { params: { slug: route.params.pslug } })).data.business
    } catch {
      notFound.value = true
    }
  }
})
const isRegister = computed(() => route.name === 'register')
const form = reactive({ name: '', email: '', login: '', password: '', password_confirmation: '' })
const error = ref('')
const loading = ref(false)
watch(isRegister, () => (error.value = ''))

async function submit() {
  loading.value = true
  error.value = ''
  try {
    if (bizMode.value) {
      await auth.portalLogin(biz.value.slug, form.login, form.password)
      await auth.fetchMe(true)
      router.push(route.query.r || `/b/${biz.value.slug}`)
    } else {
      if (isRegister.value) await auth.register(form)
      else await auth.login(form.email, form.password)
      router.push(route.query.r || (isRegister.value ? '/nuevo' : '/'))
    }
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
}
</script>

<style scoped>
.auth { min-height: 100vh; display: grid; place-items: center; padding: 1rem; background: linear-gradient(135deg, #0f172a, color-mix(in srgb, var(--accent) 55%, #0f172a)); }
.auth.main { grid-template-columns: minmax(0, 520px) minmax(0, 400px); justify-content: center; gap: 3rem; background: linear-gradient(135deg, #0f172a, #334155); }
.box { width: 100%; max-width: 400px; padding: 2rem; }
.brand { font-size: 1.3rem; font-weight: 800; }
.brand.xl { font-size: 2rem; }
.pitch { color: #e2e8f0; }
.lead { font-size: 1.2rem; color: #fff; }
.pitch ul { padding: 0; list-style: none; display: grid; gap: .8rem; color: #cbd5e1; }
.biz-head { display: flex; gap: .8rem; align-items: center; margin-bottom: 1.2rem; }
.biz-head .icon { font-size: 2.4rem; }
.notice { background: #fef3c7; color: #92400e; padding: .6rem .8rem; border-radius: 8px; }
.error { color: var(--danger); margin: 0; font-size: .9rem; }
.center { text-align: center; margin-top: 1rem; }
@media (max-width: 860px) {
  .auth.main { grid-template-columns: 1fr; gap: 1.5rem; }
  .pitch { max-width: 400px; }
}
</style>
