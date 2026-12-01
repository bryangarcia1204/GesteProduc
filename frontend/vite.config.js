import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

// Extra hosts allowed in development (custom domains of businesses), comma separated
const extraHosts = (process.env.VITE_ALLOWED_HOSTS || '').split(',').map((h) => h.trim()).filter(Boolean)

export default defineConfig({
  plugins: [vue()],
  server: {
    port: 5173,
    // listen on the LAN too: workers open the business from other devices
    host: true,
    // {slug}.localhost = address of each business; IPs are always allowed
    allowedHosts: ['localhost', '.localhost', ...extraHosts],
    proxy: {
      '/api': { target: process.env.API_URL || 'http://127.0.0.1:8010', changeOrigin: true },
    },
  },
})
