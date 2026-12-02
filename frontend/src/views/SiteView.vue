<template>
  <div class="designer">
    <div v-if="!site" class="empty">Cargando…</div>
    <template v-else>
      <!-- Panel de opciones -->
      <aside class="panel">
        <div class="panel-head">
          <h1>Página pública</h1>
          <p class="small muted">Diseña la {{ pageName.toLowerCase() }} que verán tus clientes. Los productos, precios y agotados se actualizan solos desde tu inventario.</p>
          <div class="row">
            <label class="switch"><input v-model="site.published" type="checkbox" /> {{ site.published ? 'Publicada' : 'Oculta' }}</label>
            <span class="spacer" />
            <span v-if="dirty" class="badge warn">Sin guardar</span>
            <button class="btn primary" :disabled="saving || !dirty" @click="save">{{ saving ? 'Guardando…' : 'Guardar' }}</button>
          </div>
        </div>

        <div class="tabs">
          <button v-for="(l, k) in TABS" :key="k" class="tab" :class="{ active: tab === k }" @click="tab = k">{{ l }}</button>
        </div>

        <!-- Diseño -->
        <section v-if="tab === 'design'" class="grid">
          <div>
            <div class="lbl">Plantilla</div>
            <div class="tpls">
              <button v-for="(pal, key) in palettes" :key="key" class="tpl" :class="{ sel: site.template === key }" @click="pickTemplate(key)">
                <span class="sw" :style="{ background: pal[1], borderColor: pal[0] }"><i :style="{ background: pal[0] }" /><b :style="{ background: pal[2] }" /></span>
                {{ TEMPLATE_LABELS[key] }}
              </button>
            </div>
          </div>
          <div class="form-grid">
            <label class="field">Color principal<input v-model="site.colors.primary" type="color" /></label>
            <label class="field">Fondo<input v-model="site.colors.background" type="color" /></label>
            <label class="field">Texto<input v-model="site.colors.text" type="color" /></label>
          </div>
          <div class="form-grid">
            <label class="field">Tipografía
              <select v-model="site.font">
                <option value="sans">Moderna (sans)</option><option value="serif">Clásica (serif)</option>
                <option value="rounded">Redondeada</option><option value="mono">Máquina de escribir</option>
              </select>
            </label>
            <label class="field">Disposición
              <select v-model="site.layout"><option value="grid">Tarjetas</option><option value="list">Lista (estilo carta)</option></select>
            </label>
          </div>
          <label class="field">Imagen de portada (URL)<input v-model.trim="site.cover_url" placeholder="https://…/portada.jpg" /></label>
          <label class="field">Logo: un emoji o la URL de una imagen<input v-model.trim="site.logo" placeholder="☕ o https://…/logo.png" /></label>
        </section>

        <!-- Textos -->
        <section v-else-if="tab === 'content'" class="grid">
          <label class="field">Nombre que se muestra<input v-model="site.title" maxlength="120" /></label>
          <label class="field">Frase / eslogan<input v-model="site.tagline" maxlength="190" /></label>
          <label class="field">Título de la sección de productos<input v-model="site.heading" maxlength="80" /></label>
          <label class="field">Sobre nosotros<textarea v-model="site.about" rows="5" maxlength="2000" placeholder="Cuenta tu historia, especialidades, servicios…" /></label>
          <div class="form-grid">
            <label class="field">Texto del botón principal<input v-model="site.cta.label" maxlength="60" /></label>
            <label class="field">Enlace del botón<input v-model.trim="site.cta.url" placeholder="Vacío = WhatsApp o teléfono" /></label>
          </div>
          <div class="checks">
            <label class="check"><input v-model="site.show_prices" type="checkbox" /> Mostrar precios</label>
            <label class="check"><input v-model="site.show_images" type="checkbox" /> Mostrar fotos</label>
            <label class="check"><input v-model="site.show_descriptions" type="checkbox" /> Mostrar descripciones</label>
            <label class="check"><input v-model="site.show_unavailable" type="checkbox" /> Mostrar agotados (marcados)</label>
          </div>
        </section>

        <!-- Productos -->
        <section v-else-if="tab === 'products'" class="grid">
          <p class="small muted">Elige qué se muestra y marca con ⭐ tus destacados (máx. 12). Las fotos y descripciones se editan en <RouterLink :to="{ name: 'products' }">Productos</RouterLink>.</p>
          <div v-for="c in categories" :key="c.id" class="cat">
            <label class="check cat-h">
              <input type="checkbox" :checked="!site.hidden_categories.includes(c.id)" @change="toggle(site.hidden_categories, c.id)" />
              <strong>{{ c.name }}</strong><span class="muted small">{{ c.products.length }}</span>
            </label>
            <div v-if="!site.hidden_categories.includes(c.id)" class="prods">
              <div v-for="p in c.products" :key="p.id" class="prod">
                <label class="check">
                  <input type="checkbox" :checked="!site.hidden_products.includes(p.id)" @change="toggle(site.hidden_products, p.id)" />
                  {{ p.name }} <span v-if="!p.available" class="badge danger">agotado</span>
                </label>
                <button class="star" :class="{ on: site.featured.includes(p.id) }" :title="site.featured.includes(p.id) ? 'Quitar de destacados' : 'Destacar'" @click="toggleFeatured(p.id)">★</button>
              </div>
            </div>
          </div>
        </section>

        <!-- Contacto -->
        <section v-else-if="tab === 'contact'" class="grid">
          <label class="field">Dirección<input v-model="site.contact.address" /></label>
          <label class="field">Enlace de Google Maps<input v-model.trim="site.contact.maps_url" placeholder="https://maps.google.com/…" /></label>
          <label class="field">Horario<input v-model="site.contact.hours" placeholder="Lun–Sáb 8:00–22:00" /></label>
          <div class="form-grid">
            <label class="field">Teléfono<input v-model="site.contact.phone" /></label>
            <label class="field">WhatsApp<input v-model="site.contact.whatsapp" placeholder="+53 5…" /></label>
          </div>
          <label class="field">Correo<input v-model.trim="site.contact.email" type="email" /></label>
          <label class="field">Instagram<input v-model.trim="site.contact.instagram" placeholder="https://instagram.com/…" /></label>
          <label class="field">Facebook<input v-model.trim="site.contact.facebook" placeholder="https://facebook.com/…" /></label>
        </section>

        <!-- Dirección -->
        <section v-else class="grid">
          <p class="small muted">Tu página y el acceso de tus trabajadores están en la dirección propia de tu negocio:</p>
          <AddressList :portal="portalInfo" />
          <p class="small muted">Para usar un dominio propio (ej. <em>micafe.com</em>) configúralo en <RouterLink :to="{ name: 'settings' }">Configuración</RouterLink>.</p>
          <button class="btn danger" @click="reset">Restablecer el diseño de fábrica</button>
        </section>
      </aside>

      <!-- Vista previa en vivo -->
      <div class="preview-wrap">
        <div class="row preview-bar">
          <span class="small muted">Vista previa en vivo</span>
          <span class="spacer" />
          <div class="tabs">
            <button class="tab" :class="{ active: device === 'mobile' }" @click="device = 'mobile'">📱 Móvil</button>
            <button class="tab" :class="{ active: device === 'desktop' }" @click="device = 'desktop'">🖥️ Escritorio</button>
          </div>
          <a class="btn sm" :href="portalInfo.url" target="_blank" rel="noopener">Abrir ↗</a>
        </div>
        <div class="preview" :class="device">
          <div v-if="!site.published" class="hidden-note">Página oculta: los visitantes no la ven</div>
          <PublicSite :site="site" :categories="categories" :business="business" />
        </div>
      </div>
    </template>
  </div>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { onBeforeRouteLeave } from 'vue-router'
import { useBusiness } from '../stores/business'
import { attempt } from '../api'
import PublicSite from '../components/PublicSite.vue'
import AddressList from '../components/AddressList.vue'

const TABS = { design: 'Diseño', content: 'Textos', products: 'Productos', contact: 'Contacto', address: 'Dirección' }
const TEMPLATE_LABELS = { clasica: 'Clásica', elegante: 'Elegante', fresca: 'Fresca', nocturna: 'Nocturna', moderna: 'Moderna', minimal: 'Minimal' }

const biz = useBusiness()
const tab = ref('design')
const device = ref('mobile')
const site = ref(null)
const saved = ref('')
const defaults = ref(null)
const palettes = ref({})
const categories = ref([])
const business = ref(null)
const portalInfo = ref({})
const saving = ref(false)

const pageName = computed(() => site.value?.heading || 'Carta')
const dirty = computed(() => site.value && JSON.stringify(site.value) !== saved.value)

async function load() {
  const d = await biz.get('site')
  palettes.value = d.palettes
  defaults.value = d.defaults
  categories.value = d.categories
  business.value = d.business
  portalInfo.value = d.portal
  site.value = d.site
  saved.value = JSON.stringify(d.site)
}

function pickTemplate(key) {
  const [primary, background, text] = palettes.value[key]
  site.value.template = key
  site.value.colors = { primary, background, text }
  site.value.font = key === 'elegante' ? 'serif' : key === 'minimal' ? 'mono' : 'sans'
}

function toggle(list, id) {
  const i = list.indexOf(id)
  i === -1 ? list.push(id) : list.splice(i, 1)
}
function toggleFeatured(id) {
  if (!site.value.featured.includes(id) && site.value.featured.length >= 12) return
  toggle(site.value.featured, id)
}

async function save() {
  saving.value = true
  const r = await attempt(() => biz.put('site', site.value), 'Página guardada y publicada')
  saving.value = false
  if (r) {
    site.value = r
    saved.value = JSON.stringify(r)
  }
}

function reset() {
  if (confirm('¿Volver al diseño inicial? Se perderán tus cambios al guardar.')) {
    site.value = JSON.parse(JSON.stringify(defaults.value))
    tab.value = 'design'
  }
}

const warn = (e) => { if (dirty.value) { e.preventDefault(); e.returnValue = '' } }
onBeforeRouteLeave(() => !dirty.value || confirm('Tienes cambios sin guardar. ¿Salir de todos modos?'))
onMounted(() => { load(); window.addEventListener('beforeunload', warn) })
onBeforeUnmount(() => window.removeEventListener('beforeunload', warn))
</script>

<style scoped>
.designer { display: grid; grid-template-columns: minmax(min(100%, 330px), 420px) minmax(0, 1fr); height: 100vh; }
.panel { overflow-y: auto; padding: 1.2rem; background: var(--surface); border-right: 1px solid var(--border); display: flex; flex-direction: column; gap: 1rem; }
.panel-head h1 { margin-bottom: .3rem; }
.panel-head .row { margin-top: .6rem; }
.switch { display: flex; gap: .4rem; align-items: center; font-weight: 600; font-size: .9rem; }
.lbl { font-size: .85rem; color: var(--text-2); font-weight: 500; margin-bottom: .4rem; }
.tpls { display: grid; grid-template-columns: repeat(3, 1fr); gap: .5rem; }
.tpl { display: flex; flex-direction: column; align-items: center; gap: .35rem; padding: .55rem .3rem; border: 1px solid var(--border); border-radius: 10px; background: #fff; cursor: pointer; font: inherit; font-size: .82rem; }
.tpl.sel { outline: 2px solid var(--accent); border-color: var(--accent); }
.sw { width: 100%; height: 38px; border-radius: 6px; border: 2px solid; position: relative; overflow: hidden; }
.sw i { position: absolute; left: 0; right: 0; top: 0; height: 40%; }
.sw b { position: absolute; left: 15%; width: 50%; bottom: 22%; height: 4px; border-radius: 2px; }
input[type=color] { height: 38px; padding: 2px; }
.checks { display: grid; gap: .4rem; }
.cat { border: 1px solid var(--border); border-radius: 8px; padding: .5rem .7rem; }
.cat-h { gap: .5rem; }
.cat-h .muted { margin-left: auto; }
.prods { margin: .4rem 0 0 1.4rem; display: grid; gap: .15rem; }
.prod { display: flex; align-items: center; justify-content: space-between; gap: .5rem; font-size: .9rem; }
.star { border: 0; background: none; font-size: 1.15rem; cursor: pointer; color: #cbd5e1; padding: 0 .2rem; }
.star.on { color: #f59e0b; }

.preview-wrap { display: flex; flex-direction: column; min-width: 0; background: #e2e8f0; }
.preview-bar { padding: .6rem 1rem; background: var(--surface-2); border-bottom: 1px solid var(--border); }
.preview { flex: 1; overflow-y: auto; margin: 0 auto; width: 100%; position: relative; background: #fff; }
.preview.mobile { width: 390px; max-width: 100%; margin: 1rem auto; border-radius: 26px; box-shadow: 0 20px 50px rgb(15 23 42 / .25); border: 8px solid #0f172a; }
.hidden-note { position: sticky; top: 0; z-index: 10; background: #fef3c7; color: #92400e; text-align: center; font-size: .8rem; padding: .3rem; }

@media (max-width: 1000px) {
  .designer { grid-template-columns: minmax(0, 1fr); height: auto; }
  .panel { border-right: 0; }
  .preview-wrap { min-height: 80vh; }
}
</style>
