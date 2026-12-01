# Publicar GesteProduc en Railway

Resultado: GesteProduc en internet con HTTPS, sin comprar dominio ni servidor.

| Dirección | Qué es |
|---|---|
| `https://tu-app.up.railway.app` | Plataforma: los dueños se registran y crean sus negocios |
| `https://tu-app.up.railway.app/n/mi-negocio` | Página pública del negocio (carta / catálogo) |
| `https://tu-app.up.railway.app/n/mi-negocio/acceso` | Inicio de sesión de los trabajadores de ese negocio |

Ya está preparado en el proyecto:
- `Dockerfile` — construye el frontend, instala Laravel sin dependencias de desarrollo y lo sirve todo con FrankenPHP.
- `railway.json` — le dice a Railway que use ese Dockerfile y que compruebe la salud en `/up`.
- `docker/start.sh` — al arrancar: verifica la configuración, espera a la base de datos, aplica las migraciones
  (central y de **cada negocio**) e inicia el servidor y las tareas programadas.
- `.gitignore` / `.dockerignore` — tu `.env`, tus bases de datos locales y `node_modules`/`vendor` **nunca** se suben.

Probado en local con la misma imagen y PostgreSQL 17: registro, crear negocios de cada tipo (cada uno crea su
propia base de datos), página pública, trabajadores, ventas, reportes, borrar negocios y reinicios del contenedor.

---

## 1. Subir el proyecto a GitHub

Railway despliega desde un repositorio de GitHub (privado está bien).

```bash
cd ~/GesteProduc
git init
git add .
git status            # comprueba que NO aparezcan backend/.env ni archivos .sqlite
git commit -m "GesteProduc"
# crea un repositorio vacío y privado en github.com y luego:
git remote add origin https://github.com/<tu-usuario>/gesteproduc.git
git branch -M main
git push -u origin main
```

---

## 2. Crear el proyecto en Railway

1. Entra en <https://railway.com> con tu cuenta de GitHub.
2. **New Project → Deploy from GitHub repo** → elige `gesteproduc`.
   Railway detecta `railway.json` y construye con el `Dockerfile` (el primer build tarda unos minutos).
   El primer intento fallará con *“Falta la variable APP_KEY”*: es normal, la agregas en el paso 4.
3. En el mismo proyecto: **New → Database → Add PostgreSQL**.

---

## 3. Generar la clave de la aplicación

En tu PC (una sola vez):

```bash
php -r "echo 'base64:'.base64_encode(random_bytes(32)).PHP_EOL;"
```

Guarda el resultado: es tu `APP_KEY`. **No la compartas ni la cambies después.**

---

## 4. Variables del servicio

En el servicio de la app (no en el de Postgres): **Variables → Raw Editor**, pega esto y reemplaza `APP_KEY`:

```env
APP_KEY=base64:PEGA_AQUI_TU_CLAVE
APP_URL=https://${{RAILWAY_PUBLIC_DOMAIN}}
PORTAL_SCHEME=https
TRUSTED_PROXIES=*

# Base de datos central (usuarios y negocios)
DB_CONNECTION=pgsql
DB_URL=${{Postgres.DATABASE_URL}}

# Una base de datos por negocio, en el mismo PostgreSQL
TENANT_DB_DRIVER=pgsql
TENANT_DB_HOST=${{Postgres.PGHOST}}
TENANT_DB_PORT=${{Postgres.PGPORT}}
TENANT_DB_USERNAME=${{Postgres.PGUSER}}
TENANT_DB_PASSWORD=${{Postgres.PGPASSWORD}}
TENANT_DB_MAINTENANCE=${{Postgres.PGDATABASE}}

# Límite de negocios por cuenta (cada negocio es una base de datos)
GP_MAX_BUSINESSES_PER_USER=20
```

Las expresiones `${{...}}` las rellena Railway solo, con los datos de tu PostgreSQL. Si tu servicio de base
de datos tiene otro nombre (no `Postgres`), cámbialo en esas líneas.

No pongas `APP_DEBUG=true`: el contenedor se niega a arrancar así, porque mostraría datos internos en los errores.

---

## 5. Dirección pública

En el servicio de la app: **Settings → Networking → Generate Domain**. Railway te da algo como
`gesteproduc-production.up.railway.app` con HTTPS. Railway vuelve a desplegar y, en los registros
(*Deployments → View logs*), verás:

```
✔ GesteProduc escuchando en el puerto 8080
```

Abre la dirección, crea tu cuenta de dueño y tu primer negocio. En “Mis negocios” aparece la dirección de
cada negocio (`…/n/mi-negocio`) con botón para copiarla y compartirla con clientes y trabajadores.

---

## 6. Actualizar

Cada `git push` a `main` despliega solo. Al arrancar, el contenedor aplica las migraciones nuevas a la BD
central y a la de cada negocio.

---

## 7. Respaldos

Los datos viven en el PostgreSQL de Railway (la central y una base `gp_<negocio>` por negocio). En planes de
pago, Railway ofrece copias de seguridad del volumen de Postgres (servicio Postgres → **Backups**).
Para una copia propia, desde tu PC con el cliente de PostgreSQL y la URL pública de la base
(servicio Postgres → *Connect*):

```bash
pg_dumpall --dbname="postgresql://postgres:CLAVE@HOST:PUERTO/railway" > respaldo.sql
```

---

## Alternativa sin PostgreSQL: SQLite en un volumen

Más barato para pocos negocios. No añadas Postgres; en su lugar:
1. En el servicio de la app: **Settings → Volumes → New Volume**, ruta de montaje **`/data`**.
2. Variables: solo `APP_KEY`, `APP_URL`, `PORTAL_SCHEME`, `TRUSTED_PROXIES` (sin las de base de datos).
   La BD central queda en `/data/central.sqlite` y cada negocio en `/data/tenants/<negocio>.sqlite`.
3. Opcional: `GP_BACKUP_ENABLED=true` y `GP_BACKUP_PATH=/data/backups` para una copia diaria dentro del volumen.

Limitación: con SQLite el servicio debe tener **una sola réplica**.

---

## Más adelante: con dominio propio

Si compras un dominio (ej. `tudominio.com`):
1. Railway → **Settings → Networking → Custom Domain**: añade `tudominio.com` y `*.tudominio.com`
   (Railway admite comodines) y crea en tu proveedor de DNS los registros que te indique.
2. Variable `PORTAL_DOMAIN=tudominio.com`.
3. Listo: cada negocio responde también en `https://<negocio>.tudominio.com`, y las direcciones `/n/<negocio>`
   siguen funcionando.

**Dominios propios de los negocios** (ej. `micafe.com`): el dueño lo escribe y lo verifica en
*Configuración → Dirección y dominio* (registro TXT). Después, tú, como administrador de la plataforma, lo
añades en Railway → *Networking → Custom Domain* para que Railway emita su certificado HTTPS.

---

## Seguridad que ya trae

- Contenedor sin usuario root; sin `.env` ni bases de datos locales dentro de la imagen.
- Arranque bloqueado si falta `APP_KEY` o si `APP_DEBUG` está activado.
- Errores sin datos internos; cabeceras de seguridad (CSP, HSTS, X-Frame-Options…); CORS cerrado.
- Cuentas de trabajador limitadas a su negocio; sesiones que caducan a los 14 días.
- Límites de intentos en login, registro y creación de negocios; máximo de negocios por cuenta.
- Dominios propios solo tras verificación DNS; subdominios del sistema reservados.
- `composer audit` y `npm audit` sin vulnerabilidades conocidas (diciembre 2026).

Tu parte: no compartas `APP_KEY` ni las variables de Railway, usa una contraseña fuerte en tu cuenta de
Railway/GitHub con verificación en dos pasos, y repite `composer audit` / `npm audit` de vez en cuando.
