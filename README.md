# GesteProduc — Sistema de administración moldeable

Sistema web para administrar **cafeterías, restaurantes, cantinas, bares y puntos de venta**.
Al crear un negocio eliges el tipo de servicio y el sistema:

1. **Guarda sus datos en la base de datos de su dueño** (un archivo SQLite por dueño, o una BD MySQL/PostgreSQL por dueño; todos sus negocios viven dentro, separados por `business_id`).
2. **Instala solo los módulos de ese tipo** (solo crea las tablas que necesita).
3. **Despliega una interfaz dedicada**: el menú, las pantallas, los permisos y la API se adaptan a los módulos del negocio.
4. **Le da una dirección propia** (`/n/slug` en la plataforma; con dominio, `slug.tudominio.com`; en local también
   `slug.localhost:5173` y un puerto desde `5201`; y, si quieres, un dominio propio verificado) donde se muestra su **página pública** y entran **sus trabajadores**.
5. **Genera su página pública** (carta, menú o catálogo) que el dueño diseña y que se actualiza sola con los productos.

📖 **Guía completa de cada tipo de negocio, cuentas, direcciones y página pública: [docs/NEGOCIOS.md](docs/NEGOCIOS.md)**

| Tipo | Módulos además del núcleo (venta, productos, inventario, caja, reportes) |
|---|---|
| ☕ Cafetería | Mesas, órdenes, barra de preparación |
| 🍽️ Restaurante | Mesas, comandas a cocina (KDS), reservaciones, proveedores/compras |
| 🥘 Cantina | Clientes con crédito (fiado), proveedores/compras |
| 🍸 Bar | Mesas, cuentas abiertas por cliente, barra, proveedores/compras |
| 🛒 Punto de venta | Código de barras, clientes con crédito, proveedores/compras |

## Tecnologías

- **Backend:** PHP 8.4 + Laravel 13 (API REST, autenticación con Sanctum)
- **Frontend:** Vue 3 + Vite + Pinia + Vue Router
- **Bases de datos:** una BD central (usuarios, negocios y accesos) + una BD por dueño con los datos de todos sus negocios

## Inicio rápido

```bash
cd /home/blackmask12/GesteProduc
./start.sh
```

- Plataforma (dueños): <http://localhost:5173>
- Cada negocio: `http://<slug>.localhost:5173` o `http://localhost:<puerto>` (ver “Mis negocios”).
  Ahí está su página pública y, en `/acceso`, el inicio de sesión de sus trabajadores.

O por separado:

```bash
# API (puerto 8010)
cd backend
PHP_CLI_SERVER_WORKERS=4 php artisan serve --port=8010 --no-reload

# Frontend (puerto 5173)
cd frontend
npm run dev

# Un puerto por negocio (5201, 5202…), opcional
cd frontend
node portals.mjs

# Tras actualizar el código: migrar también la BD de cada dueño
cd backend
php artisan tenants:migrate            # todas; o solo un dueño: tenants:migrate 12 / tenants:migrate mi-negocio

# Una sola vez, si vienes de la versión con una BD por negocio: pasa sus datos a la BD del dueño
# (idempotente; --dry-run simula). Antes, `php artisan gp:backup` (respalda también las BD viejas aún sin pasar).
# Cada negocio solo deja su BD vieja cuando los conteos de filas de la copia coinciden.
#   --finish       si un paso se cortó tras copiar: solo lo completa (sin copiar de nuevo), si los conteos coinciden
#   --archive      SQLite: mueve las BD viejas a storage/app/tenants/legacy (MySQL/PostgreSQL: no hace nada)
#   --drop-legacy  cualquier motor: borra la BD vieja (DROP DATABASE en MySQL/PostgreSQL) tras verificar la copia;
#                  pide confirmación por negocio salvo --force
php artisan gp:consolidate
```

## Arquitectura

```
GesteProduc/
├── backend/                         Laravel API
│   ├── config/business_types.php    ← catálogo de tipos de negocio y sus módulos
│   ├── config/tenancy.php           ← motor de BD para los negocios
│   ├── app/Services/TenantManager.php  crea / conecta / elimina la BD de cada dueño
│   ├── app/Http/Middleware/
│   │   ├── IdentifyBusiness.php     cambia la conexión "tenant" a la BD del dueño y fija el negocio
│   │   ├── RequireModule.php        bloquea endpoints de módulos no instalados
│   │   └── RequireRole.php          permisos por rol
│   ├── app/Models/Tenant/*          modelos de la BD del dueño (filtro automático por business_id)
│   ├── database/migrations/         BD central
│   ├── database/migrations/tenant/  BD de cada dueño, una carpeta por módulo
│   │   ├── core/  tables/  reservations/  customers/  suppliers/
│   └── storage/app/tenants/owner-{id}.sqlite las BD de los dueños (modo SQLite)
└── frontend/                        Vue 3
    └── src/
        ├── modules.js               menú generado según módulos y rol
        ├── stores/business.js       negocio activo, llamadas a /api/b/{slug}/...
        └── views/                   POS, mesas, cocina, caja, inventario, reportes…
```

**Flujo al crear un negocio** (`POST /api/businesses`):
registro en la BD central → creación de la BD del dueño (solo la primera vez) → migraciones de `core` + las de los
módulos de todos sus negocios → datos de ejemplo opcionales (con `business_id`). Si algo falla, se borran las filas del
negocio (y la BD si era la primera) y el registro.

**Aislamiento:** todos los modelos de `app/Models/Tenant` filtran por el negocio en uso y rellenan `business_id` al crear;
sin negocio activo la consulta falla. Un socio entra a la BD del dueño a través de su vínculo en la BD central, pero solo
ve las filas de su negocio.

**Cada petición del negocio** (`/api/b/{slug}/...`): se verifica que el usuario pertenezca al negocio,
se conecta la BD de su dueño, se fija el negocio y se comprueba que el módulo esté habilitado.

## Usar MySQL o PostgreSQL para los negocios

En `backend/.env`:

```env
TENANT_DB_DRIVER=mysql        # o pgsql
TENANT_DB_HOST=127.0.0.1
TENANT_DB_PORT=3306
TENANT_DB_USERNAME=usuario_con_permiso_create_database
TENANT_DB_PASSWORD=secreto
TENANT_DB_PREFIX=gp_          # cada negocio → gp_<slug>
```

Los negocios ya creados conservan su motor; el cambio solo aplica a los nuevos.

## Agregar un nuevo tipo de negocio o módulo

- **Nuevo tipo** (p. ej. panadería): agrega una entrada en `config/business_types.php` con sus módulos y productos de ejemplo. No hace falta tocar nada más.
- **Nuevo módulo:** crea `database/migrations/tenant/<modulo>/`, sus modelos y controlador, protege las rutas con `->middleware('module:<modulo>')` y agrega la entrada en `frontend/src/modules.js`.

## Cuentas

- **Cuenta GesteProduc** (correo): para dueños. Crea y administra negocios desde la plataforma.
- **Cuenta de trabajador** (usuario): la crea el dueño en *Configuración → Equipo*. Pertenece a un solo negocio y solo
  puede entrar por la dirección de ese negocio; no puede crear negocios ni ver otros.

## Roles

| Rol | Acceso |
|---|---|
| Dueño / Administrador | Todo (productos, inventario, compras, reportes, configuración, equipo) |
| Cajero | Vender, cobrar, caja, clientes |
| Mesero | Tomar órdenes y mesas (no cobra) |
| Cocina | Pantalla de cocina/barra |

## Publicar en internet (Railway)

Guía paso a paso: **[docs/DESPLIEGUE-RAILWAY.md](docs/DESPLIEGUE-RAILWAY.md)**.

Ya incluido: `Dockerfile` (API + frontend en un solo contenedor), `railway.json` y `docker/start.sh`
(migra la BD central y la de cada negocio al arrancar). Sin dominio propio, cada negocio queda en
`https://tu-app.up.railway.app/n/<negocio>` y sus trabajadores entran en `/n/<negocio>/acceso`.
