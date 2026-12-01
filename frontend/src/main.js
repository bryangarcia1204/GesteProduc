import { createApp } from 'vue'
import { createPinia } from 'pinia'
import App from './App.vue'
import router from './router'
import { resolvePortal } from './portal'
import './style.css'

// The address decides the mode (main platform or a business' own address),
// so it is resolved before the first navigation.
resolvePortal().then(() => {
  createApp(App).use(createPinia()).use(router).mount('#app')
})
