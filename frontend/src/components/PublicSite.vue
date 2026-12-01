<template>
  <div class="site" :class="[`tpl-${site.template}`, `font-${site.font}`, `layout-${site.layout}`]" :style="vars">
    <!-- Cabecera -->
    <header class="hero" :class="{ cover: coverUrl }" :style="coverUrl ? { backgroundImage: `url(${JSON.stringify(coverUrl)})` } : null">
      <div class="hero-in">
        <div v-if="site.logo" class="logo">
          <img v-if="isUrl(site.logo)" :src="site.logo" alt="" />
          <span v-else>{{ site.logo }}</span>
        </div>
        <h1>{{ site.title || business.name }}</h1>
        <p v-if="site.tagline" class="tagline">{{ site.tagline }}</p>
        <div class="hero-actions">
          <a v-if="ctaHref && site.cta?.label" class="cta" :href="ctaHref" target="_blank" rel="noopener">{{ site.cta.label }}</a>
          <span v-if="site.contact?.hours" class="chip">🕒 {{ site.contact.hours }}</span>
        </div>
      </div>
    </header>

    <!-- Navegación por categorías -->
    <nav v-if="visibleCategories.length > 1" class="catnav">
      <a v-for="c in visibleCategories" :key="c.id" :href="`#cat-${c.id}`" @click.prevent="scrollTo(c.id)">{{ c.name }}</a>
    </nav>

    <main class="body">
      <!-- Destacados -->
      <section v-if="featured.length" class="featured">
        <h2 class="sec-title">⭐ Destacados</h2>
        <div class="feat-row">
          <article v-for="p in featured" :key="p.id" class="feat" :class="{ off: !p.available }">
            <img v-if="site.show_images && p.image_url" :src="p.image_url" alt="" loading="lazy" />
            <div class="feat-body">
              <strong>{{ p.name }}</strong>
              <span v-if="site.show_prices && p.price !== null" class="price">{{ money(p.price) }}</span>
            </div>
          </article>
        </div>
      </section>

      <h2 class="sec-title main-title">{{ site.heading }}</h2>
      <p v-if="!visibleCategories.length" class="empty">Pronto publicaremos nuestros productos.</p>

      <section v-for="c in visibleCategories" :id="`cat-${c.id}`" :key="c.id" class="category" :style="{ '--cat': c.color || 'var(--p)' }">
        <h3 class="cat-title">{{ c.name }}</h3>
        <div class="items">
          <article v-for="p in c.products" :key="p.id" class="item" :class="{ off: !p.available, 'has-img': site.show_images && p.image_url }">
            <img v-if="site.show_images && p.image_url" class="thumb" :src="p.image_url" alt="" loading="lazy" />
            <div class="info">
              <div class="line">
                <span class="name">{{ p.name }}</span>
                <span class="dots" aria-hidden="true" />
                <span v-if="site.show_prices && p.price !== null" class="price">{{ money(p.price) }}</span>
              </div>
              <p v-if="site.show_descriptions && p.description" class="desc">{{ p.description }}</p>
              <span v-if="!p.available" class="soldout">Agotado</span>
            </div>
          </article>
        </div>
      </section>

      <!-- Sobre nosotros y contacto -->
      <section v-if="site.about || hasContact" class="about">
        <div v-if="site.about" class="about-text">
          <h2 class="sec-title">Sobre nosotros</h2>
          <p>{{ site.about }}</p>
        </div>
        <div v-if="hasContact" class="contact">
          <h2 class="sec-title">Visítanos</h2>
          <ul>
            <li v-if="c.address">📍 <a v-if="safe(c.maps_url)" :href="safe(c.maps_url)" target="_blank" rel="noopener">{{ c.address }}</a><span v-else>{{ c.address }}</span></li>
            <li v-if="c.hours">🕒 {{ c.hours }}</li>
            <li v-if="c.phone">📞 <a :href="`tel:${c.phone.replace(/[^\d+]/g, '')}`">{{ c.phone }}</a></li>
            <li v-if="c.whatsapp">💬 <a :href="waLink" target="_blank" rel="noopener">WhatsApp {{ c.whatsapp }}</a></li>
            <li v-if="c.email">✉️ <a :href="`mailto:${c.email}`">{{ c.email }}</a></li>
          </ul>
          <div class="social">
            <a v-if="safe(c.instagram)" :href="safe(c.instagram)" target="_blank" rel="noopener">Instagram</a>
            <a v-if="safe(c.facebook)" :href="safe(c.facebook)" target="_blank" rel="noopener">Facebook</a>
          </div>
        </div>
      </section>
    </main>

    <footer class="foot">
      <span>{{ business.type_info?.icon }} {{ site.title || business.name }}</span>
      <span class="made">Hecho con GesteProduc</span>
    </footer>
  </div>
</template>

<script setup>
import { computed } from 'vue'

const props = defineProps({
  site: { type: Object, required: true },
  categories: { type: Array, default: () => [] },
  business: { type: Object, required: true },
})

const FONTS = {
  sans: "system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif",
  serif: "Georgia, 'Times New Roman', 'Palatino Linotype', serif",
  rounded: "ui-rounded, 'SF Pro Rounded', 'Nunito', 'Varela Round', system-ui, sans-serif",
  mono: "ui-monospace, 'SFMono-Regular', Menlo, Consolas, monospace",
}

const c = computed(() => props.site.contact || {})
const vars = computed(() => ({
  '--p': props.site.colors.primary,
  '--bg': props.site.colors.background,
  '--fg': props.site.colors.text,
  '--font': FONTS[props.site.font] || FONTS.sans,
}))

const isUrl = (v) => /^https?:\/\//i.test(v || '')
/** Only web, phone and mail links are rendered. */
const safe = (v) => (/^(https?:\/\/|tel:|mailto:)/i.test(v || '') ? v : null)
const coverUrl = computed(() => (isUrl(props.site.cover_url) ? props.site.cover_url : null))
const waLink = computed(() => `https://wa.me/${(c.value.whatsapp || '').replace(/\D/g, '')}`)
const ctaHref = computed(() => safe(props.site.cta?.url) || (c.value.whatsapp ? waLink.value : c.value.phone ? `tel:${c.value.phone.replace(/[^\d+]/g, '')}` : null))
const hasContact = computed(() => ['address', 'hours', 'phone', 'whatsapp', 'email', 'instagram', 'facebook'].some((k) => c.value[k]))

/** Applies the visibility options (the server does it too for visitors). */
const visibleCategories = computed(() => {
  const hiddenC = new Set(props.site.hidden_categories || [])
  const hiddenP = new Set(props.site.hidden_products || [])
  return props.categories
    .filter((cat) => !hiddenC.has(cat.id))
    .map((cat) => ({ ...cat, products: cat.products.filter((p) => !hiddenP.has(p.id) && (props.site.show_unavailable || p.available)) }))
    .filter((cat) => cat.products.length)
})

const featured = computed(() => {
  const all = visibleCategories.value.flatMap((cat) => cat.products)
  return (props.site.featured || []).map((id) => all.find((p) => p.id === id)).filter(Boolean)
})

function money(v) {
  try {
    return new Intl.NumberFormat('es', { style: 'currency', currency: props.business.currency || 'USD' }).format(Number(v))
  } catch {
    return `${props.business.currency || ''} ${Number(v).toFixed(2)}`
  }
}

function scrollTo(id) {
  document.getElementById(`cat-${id}`)?.scrollIntoView({ behavior: 'smooth', block: 'start' })
}
</script>

<style scoped>
.site {
  --soft: color-mix(in srgb, var(--p) 10%, var(--bg));
  --line: color-mix(in srgb, var(--fg) 14%, transparent);
  --muted: color-mix(in srgb, var(--fg) 62%, var(--bg));
  --radius: 14px;
  container-type: inline-size;
  min-height: 100%;
  background: var(--bg);
  color: var(--fg);
  font-family: var(--font);
  line-height: 1.45;
}
a { color: inherit; }

/* ---- cabecera ---- */
.hero { padding: 3rem 1.25rem 2.5rem; text-align: center; background: var(--soft); background-size: cover; background-position: center; position: relative; }
.hero.cover { color: #fff; padding: 5rem 1.25rem 3.5rem; }
.hero.cover::before { content: ''; position: absolute; inset: 0; background: linear-gradient(180deg, rgb(0 0 0 / .35), rgb(0 0 0 / .6)); }
.hero-in { position: relative; max-width: 720px; margin: 0 auto; }
.logo { font-size: 3.2rem; line-height: 1; margin-bottom: .6rem; }
.logo img { width: 88px; height: 88px; object-fit: cover; border-radius: 50%; border: 3px solid var(--bg); }
.hero h1 { margin: 0; font-size: clamp(1.9rem, 6cqi, 3rem); letter-spacing: -.01em; }
.tagline { margin: .5rem 0 0; font-size: 1.1rem; opacity: .85; }
.hero-actions { display: flex; gap: .6rem; justify-content: center; flex-wrap: wrap; margin-top: 1.4rem; align-items: center; }
.cta { background: var(--p); color: #fff; text-decoration: none; padding: .75rem 1.4rem; border-radius: 999px; font-weight: 700; box-shadow: 0 6px 18px color-mix(in srgb, var(--p) 35%, transparent); }
.cta:hover { filter: brightness(1.08); }
.chip { font-size: .9rem; padding: .45rem .8rem; border-radius: 999px; background: color-mix(in srgb, var(--bg) 70%, transparent); color: var(--fg); }

/* ---- navegación ---- */
.catnav { position: sticky; top: 0; z-index: 5; display: flex; gap: .4rem; overflow-x: auto; padding: .7rem 1rem; background: color-mix(in srgb, var(--bg) 92%, transparent); backdrop-filter: blur(8px); border-bottom: 1px solid var(--line); scrollbar-width: none; }
.catnav a { flex-shrink: 0; text-decoration: none; padding: .4rem .9rem; border-radius: 999px; border: 1px solid var(--line); font-size: .9rem; white-space: nowrap; }
.catnav a:hover { border-color: var(--p); color: var(--p); }

/* ---- cuerpo ---- */
.body { max-width: 1040px; margin: 0 auto; padding: 1.5rem 1.1rem 3rem; }
.sec-title { font-size: 1.35rem; margin: 2rem 0 1rem; }
.main-title { font-size: 1.7rem; text-align: center; margin-top: 1.5rem; }
.empty { text-align: center; color: var(--muted); }
.category { margin-top: 2rem; scroll-margin-top: 60px; }
.cat-title { font-size: 1.15rem; margin: 0 0 .9rem; padding-bottom: .4rem; border-bottom: 2px solid var(--cat); display: inline-block; }

.items { display: grid; gap: .9rem; grid-template-columns: 1fr; }
@container (min-width: 560px) { .layout-grid .items { grid-template-columns: repeat(2, 1fr); } }
@container (min-width: 880px) { .layout-grid .items { grid-template-columns: repeat(3, 1fr); } }
@container (min-width: 760px) { .layout-list .items { grid-template-columns: repeat(2, 1fr); column-gap: 2.5rem; } }

.item { position: relative; display: flex; gap: .8rem; }
.item.off { opacity: .55; }
.layout-grid .item { flex-direction: column; background: var(--surface, color-mix(in srgb, var(--bg) 94%, var(--fg))); border-radius: var(--radius); overflow: hidden; border: 1px solid var(--line); }
.layout-grid .item .info { padding: .8rem .9rem .9rem; }
.layout-grid .thumb { width: 100%; aspect-ratio: 4 / 3; object-fit: cover; }
.layout-list .item { padding: .5rem 0; border-bottom: 1px dashed var(--line); align-items: center; }
.layout-list .thumb { width: 64px; height: 64px; border-radius: 10px; object-fit: cover; flex-shrink: 0; }
.info { flex: 1; min-width: 0; }
.line { display: flex; align-items: baseline; gap: .5rem; }
.name { font-weight: 650; }
.dots { flex: 1; }
.layout-list .dots { border-bottom: 2px dotted var(--line); transform: translateY(-4px); }
.price { font-weight: 700; color: var(--p); white-space: nowrap; font-variant-numeric: tabular-nums; }
.desc { margin: .3rem 0 0; font-size: .9rem; color: var(--muted); }
.soldout { display: inline-block; margin-top: .35rem; font-size: .72rem; font-weight: 700; text-transform: uppercase; letter-spacing: .05em; padding: .15rem .5rem; border-radius: 6px; background: var(--fg); color: var(--bg); }

/* ---- destacados ---- */
.feat-row { display: flex; gap: .9rem; overflow-x: auto; padding-bottom: .4rem; scroll-snap-type: x mandatory; }
.feat { flex: 0 0 200px; scroll-snap-align: start; border-radius: var(--radius); overflow: hidden; background: var(--soft); border: 1px solid var(--line); }
.feat.off { opacity: .55; }
.feat img { width: 100%; aspect-ratio: 4 / 3; object-fit: cover; display: block; }
.feat-body { padding: .7rem .8rem; display: flex; flex-direction: column; gap: .2rem; }

/* ---- sobre / contacto ---- */
.about { display: grid; gap: 1.5rem; margin-top: 2.5rem; padding-top: 1rem; border-top: 1px solid var(--line); }
@container (min-width: 700px) { .about { grid-template-columns: 1fr 1fr; } }
.about p { margin: 0; white-space: pre-line; }
.contact ul { list-style: none; padding: 0; margin: 0; display: grid; gap: .5rem; }
.social { display: flex; gap: .6rem; margin-top: .9rem; }
.social a { text-decoration: none; padding: .4rem .9rem; border-radius: 999px; background: var(--p); color: #fff; font-size: .88rem; font-weight: 600; }

.foot { display: flex; justify-content: space-between; gap: 1rem; flex-wrap: wrap; padding: 1.2rem 1.25rem; font-size: .85rem; border-top: 1px solid var(--line); color: var(--muted); }
.made { opacity: .75; }

/* ---- fuentes ---- */
.font-serif h1, .font-serif .sec-title, .font-serif .cat-title { font-weight: 600; }

/* ---- plantillas ---- */
/* Clásica: cálida, bordes suaves */
.tpl-clasica .hero:not(.cover) { background: linear-gradient(180deg, var(--soft), var(--bg)); border-bottom: 1px solid var(--line); }
.tpl-clasica .cat-title { font-family: Georgia, serif; font-style: italic; border-bottom-style: double; border-bottom-width: 3px; }

/* Elegante: centrada, títulos espaciados, sin tarjetas pesadas */
.tpl-elegante .hero:not(.cover) { background: var(--bg); border-bottom: 1px solid var(--line); }
.tpl-elegante .hero h1 { font-weight: 400; letter-spacing: .04em; }
.tpl-elegante .main-title, .tpl-elegante .cat-title, .tpl-elegante .sec-title { text-transform: uppercase; letter-spacing: .18em; font-size: 1rem; font-weight: 600; }
.tpl-elegante .category { text-align: center; }
.tpl-elegante .cat-title { border: 0; color: var(--p); }
.tpl-elegante .item { text-align: left; }
.tpl-elegante.layout-grid .item { background: transparent; border: 0; border-bottom: 1px solid var(--line); border-radius: 0; }
.tpl-elegante .cta { border-radius: 2px; box-shadow: none; letter-spacing: .08em; text-transform: uppercase; font-size: .85rem; }

/* Fresca: redondeada y colorida */
.tpl-fresca { --radius: 22px; }
.tpl-fresca .hero:not(.cover) { background: radial-gradient(circle at 20% 0%, color-mix(in srgb, var(--p) 22%, var(--bg)), var(--bg) 70%); }
.tpl-fresca .cat-title { border: 0; background: color-mix(in srgb, var(--cat) 18%, var(--bg)); padding: .35rem .9rem; border-radius: 999px; }
.tpl-fresca.layout-grid .item { border: 0; background: color-mix(in srgb, var(--cat) 7%, var(--bg)); }

/* Nocturna: oscura con brillo */
.tpl-nocturna .hero:not(.cover) { background: radial-gradient(ellipse at top, color-mix(in srgb, var(--p) 40%, var(--bg)), var(--bg) 70%); }
.tpl-nocturna .hero h1 { text-shadow: 0 0 24px color-mix(in srgb, var(--p) 70%, transparent); }
.tpl-nocturna.layout-grid .item { background: color-mix(in srgb, var(--fg) 5%, var(--bg)); border-color: color-mix(in srgb, var(--p) 25%, transparent); }
.tpl-nocturna .price { text-shadow: 0 0 12px color-mix(in srgb, var(--p) 60%, transparent); }
.tpl-nocturna .catnav a:hover { box-shadow: 0 0 12px color-mix(in srgb, var(--p) 50%, transparent); }

/* Moderna: tarjetas limpias con sombra */
.tpl-moderna .hero:not(.cover) { background: var(--p); color: #fff; }
.tpl-moderna .hero:not(.cover) .cta { background: #fff; color: var(--p); }
.tpl-moderna.layout-grid .item { background: #fff; border: 0; box-shadow: 0 1px 3px rgb(15 23 42 / .08), 0 4px 14px rgb(15 23 42 / .05); }
.tpl-moderna .cat-title { border: 0; border-left: 4px solid var(--cat); padding-left: .6rem; }

/* Minimal: solo tipografía y líneas */
.tpl-minimal { --radius: 0; }
.tpl-minimal .hero:not(.cover) { background: var(--bg); text-align: left; border-bottom: 2px solid var(--fg); }
.tpl-minimal .hero-in { margin: 0; max-width: 1040px; }
.tpl-minimal .hero-actions { justify-content: flex-start; }
.tpl-minimal .cta { border-radius: 0; box-shadow: none; }
.tpl-minimal.layout-grid .item { border: 0; border-top: 1px solid var(--fg); background: transparent; }
.tpl-minimal .cat-title { border-bottom: 0; text-transform: uppercase; letter-spacing: .1em; font-size: .9rem; }
</style>
