#!/usr/bin/env node
/**
 * Opens one port per business (5201, 5202, …) and forwards it to the web app.
 *
 * At http://<this-computer>:<port> the app knows which business it is (the
 * API resolves the port), shows its public page and the sign-in of its staff.
 * Useful in a local network without DNS: each business has its own door.
 *
 * It is a raw TCP forward, so HTTP and websockets (Vite hot reload) both work.
 * New businesses get their port automatically (the list is refreshed).
 *
 *   node portals.mjs            # API at http://127.0.0.1:8010, app at 127.0.0.1:5173
 *   API_URL=… TARGET_PORT=… node portals.mjs
 *   PORTALS_TOKEN=…   # needed only if the API is on another machine
 */
import net from 'node:net'

const API = process.env.API_URL || 'http://127.0.0.1:8010'
const TARGET_HOST = process.env.TARGET_HOST || '127.0.0.1'
const TARGET_PORT = Number(process.env.TARGET_PORT || 5173)
const BIND = process.env.PORTALS_BIND || '0.0.0.0'
const REFRESH_MS = 10_000

const servers = new Map() // port -> { server, slug }

function open(port, slug) {
  const server = net.createServer((client) => {
    const upstream = net.connect(TARGET_PORT, TARGET_HOST)
    client.pipe(upstream).pipe(client)
    const close = () => { client.destroy(); upstream.destroy() }
    client.on('error', close)
    upstream.on('error', close)
  })
  server.on('error', (e) => {
    console.error(`✘ ${slug}: no se pudo abrir el puerto ${port} (${e.code})`)
    servers.delete(port)
  })
  server.listen(port, BIND, () => console.log(`✔ ${slug.padEnd(24)} → http://localhost:${port}`))
  servers.set(port, { server, slug })
}

async function sync() {
  let list
  try {
    const headers = { Accept: 'application/json' }
    if (process.env.PORTALS_TOKEN) headers['X-Portals-Token'] = process.env.PORTALS_TOKEN
    const r = await fetch(`${API}/api/portal/ports`, { headers })
    if (!r.ok) throw new Error(`HTTP ${r.status}`)
    list = await r.json()
  } catch (e) {
    if (!sync.warned) console.error(`No se pudo leer la lista de puertos (${e.message}). ¿API caída o falta PORTALS_TOKEN?`)
    sync.warned = true
    return
  }
  const wanted = new Map(list.map((b) => [b.port, b.slug]))
  for (const [port, slug] of wanted) {
    const cur = servers.get(port)
    if (!cur) open(port, slug)
    else cur.slug = slug
  }
  for (const [port, { server, slug }] of servers) {
    if (!wanted.has(port)) {
      server.close()
      servers.delete(port)
      console.log(`– ${slug}: puerto ${port} cerrado`)
    }
  }
}

console.log(`Puertos de negocios → ${TARGET_HOST}:${TARGET_PORT}`)
await sync()
setInterval(sync, REFRESH_MS)
