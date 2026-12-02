# GesteProduc — Cómo funciona cada negocio

Esta guía explica qué es GesteProduc, cómo se crea y se usa cada tipo de negocio,
quién entra por dónde y cómo se diseña la página pública (carta o catálogo).
Al final hay una sección técnica para quien instala o mantiene el sistema.

---

## 1. Las dos “puertas” de GesteProduc

GesteProduc tiene **dos tipos de dirección** y **dos tipos de cuenta**.

| | Plataforma GesteProduc | Dirección de cada negocio |
|---|---|---|
| **Dónde** | `https://tu-app.up.railway.app` (local: `localhost:5173`) | `https://tu-app.up.railway.app/n/la-esquina` · con dominio: `la-esquina.tudominio.com` · `micafe.com` |
| **Quién entra** | Dueños con **cuenta GesteProduc** (correo + contraseña) | **Trabajadores** del negocio (usuario + contraseña) y el dueño |
| **Qué se ve** | “Mis negocios”, crear negocios, avisos, diseño de páginas, dominios | La **página pública** del negocio (carta/catálogo) y, tras iniciar sesión, el panel de ese negocio |
| **Qué NO se puede** | — | Crear negocios, ver otros negocios, entrar a la plataforma |

### Cuenta GesteProduc (dueño)
- Se crea en `/registro` con nombre, correo y contraseña. No hace falta trabajar en ningún negocio.
- Con ella puedes **crear todos los negocios que quieras**; todos viven en tu propia base de datos, separados por negocio.
- Desde “Mis negocios” ves, de todos tus negocios: ventas de hoy, avisos, la dirección de
  cada uno, y botones para **Administrar**, **Diseñar página** y **Ver página**.

### Cuenta de trabajador
- La crea el dueño (o un administrador) en **Configuración → Equipo → Nuevo trabajador**:
  nombre, **usuario** (ej. `maria`), contraseña y rol.
- **Pertenece a un solo negocio.** Solo puede iniciar sesión en la dirección de ese negocio
  (`/acceso`). Si intenta entrar por la plataforma principal, se le indica que use la dirección de su negocio.
- No puede crear negocios ni ver otros. Si el negocio se elimina, sus cuentas de trabajador también.
- El dueño puede cambiarle el rol, ponerle una nueva contraseña (🔑, cierra sus sesiones abiertas) o eliminarla.

> **Socios:** si alguien ya tiene cuenta GesteProduc (por ejemplo, un socio que también tiene
> sus propios negocios), se le puede agregar con **“Socio con cuenta GesteProduc”** indicando su correo.
> Esa persona entra con su correo tanto en la plataforma como en la dirección del negocio.

### Roles dentro de un negocio

| Rol | Puede |
|---|---|
| **Dueño** | Todo, incluido eliminar el negocio |
| **Administrador** | Productos, inventario, compras, reportes, configuración, equipo, diseño de la página pública, dominio |
| **Cajero** | Vender, cobrar, abrir/cerrar caja, clientes y crédito |
| **Mesero** | Tomar órdenes, mesas, cuentas y reservaciones (no cobra) |
| **Cocina / Barra** | Pantalla de preparación |

---

## 2. La dirección propia de cada negocio

Al crear un negocio, GesteProduc le asigna automáticamente **un identificador** (el *slug*,
sacado del nombre: “Café La Esquina” → `cafe-la-esquina`) y con él su dirección:

1. **Dirección en la plataforma** (siempre, no hace falta comprar dominio)
   - `https://tu-app.up.railway.app/n/cafe-la-esquina` → página pública
   - `https://tu-app.up.railway.app/n/cafe-la-esquina/acceso` → inicio de sesión de los trabajadores
2. **Subdominio** (solo si la plataforma tiene dominio propio, `PORTAL_DOMAIN`)
   - `https://cafe-la-esquina.tudominio.com` (en desarrollo: `http://cafe-la-esquina.localhost:5173`)
3. **Dominio propio del negocio** (opcional): en **Configuración → Dirección y dominio** escribes `micafe.com`.
   GesteProduc te muestra los registros DNS a crear: un `TXT` que prueba que el dominio es tuyo y un `CNAME`
   que lo apunta a la plataforma. Pulsas **Verificar ahora**. Mientras no se verifique, el dominio no muestra
   tu negocio. En Railway, además, el administrador de la plataforma añade ese dominio en *Networking*.
4. **Puerto propio** (solo en una instalación local, sin internet): `http://192.168.1.10:5203`.

En la dirección del negocio:
- la raíz muestra la **página pública** (lo que ven los clientes);
- `/acceso` es el **inicio de sesión de los trabajadores** (botón “🔑 Trabajadores” en la página);
- tras iniciar sesión se abre el panel de ese negocio, y solo de ese. Un trabajador nunca ve
  “Mis negocios” ni otros negocios, aunque la plataforma y el negocio compartan dirección.

Las direcciones de cada negocio aparecen en “Mis negocios”, en **Configuración** y en
**Página pública → Dirección**, con botón para copiarlas.

---

## 3. La página pública (carta, menú o catálogo)

Cada negocio tiene una página para sus clientes que **se actualiza sola desde el negocio**:

- Muestra los **productos activos**, agrupados por categoría, con su **precio actual**.
- Si un producto con control de inventario llega a **0**, aparece como **“Agotado”**
  (o se oculta, si así lo eliges).
- Si desactivas un producto, desaparece de la página. Si cambias un precio, cambia en la página.
- La página abierta se refresca sola cada minuto.

### Diseñarla
Menú del negocio → **🌐 Página pública** (dueño o administrador). A la izquierda las opciones,
a la derecha una **vista previa en vivo** (móvil o escritorio). Nada se publica hasta pulsar **Guardar**.

| Pestaña | Qué decides |
|---|---|
| **Diseño** | Plantilla (Clásica, Elegante, Fresca, Nocturna, Moderna, Minimal), colores principal/fondo/texto, tipografía, disposición en tarjetas o en lista estilo carta, imagen de portada, logo (emoji o imagen) |
| **Textos** | Nombre visible, eslogan, título de la sección (“Carta”, “Menú del día”, “Catálogo”…), “Sobre nosotros”, texto y enlace del botón principal; mostrar u ocultar precios, fotos, descripciones y agotados |
| **Productos** | Qué categorías y productos se muestran y cuáles son ⭐ **destacados** (hasta 12, salen arriba) |
| **Contacto** | Dirección y enlace de Google Maps, horario, teléfono, WhatsApp, correo, Instagram, Facebook |
| **Dirección** | Las direcciones del negocio y restablecer el diseño de fábrica |

- El interruptor **Publicada / Oculta** decide si los visitantes pueden verla.
- Las **fotos y descripciones** de cada producto se ponen en **Productos → Editar** (URL de la imagen).
- El **botón principal** lleva al enlace que indiques; si lo dejas vacío, abre WhatsApp (o llama al teléfono).
- Por seguridad solo se aceptan enlaces `https://`, `http://`, `tel:` y `mailto:`.

---

## 4. Cada tipo de negocio

Todos los tipos comparten el **núcleo**: venta rápida (POS), productos y categorías,
inventario con movimientos, caja por turnos y reportes. Cada tipo agrega sus módulos y
arranca con una página pública pensada para él.

### ☕ Cafetería
**Módulos extra:** mesas, órdenes, barra de preparación.
**Página pública inicial:** “Nuestra carta”, plantilla *Clásica*, botón “Pide por WhatsApp”.

Cómo trabaja:
1. **Cajero** abre la caja con el fondo inicial (**Caja → Abrir**).
2. Venta en mostrador desde **Vender**, o el **mesero** abre una orden en una **mesa**
   (*Mesas y órdenes*). Tipos de orden: mostrador, mesa y para llevar.
3. Los productos marcados “Enviar a barra” (cafés, repostería preparada) aparecen en la
   pantalla **Barra**: *pendiente → preparando → listo → servido*. Bebidas embotelladas no pasan por barra.
4. El cajero cobra (efectivo, tarjeta o transferencia). Al cobrar, la mesa queda libre y se descuenta el inventario.
5. Al final del turno, **cerrar caja**: el sistema calcula lo esperado y muestra la diferencia.

### 🍽️ Restaurante
**Módulos extra:** mesas, comandas a cocina (KDS), reservaciones, proveedores y compras.
**Página pública inicial:** “Carta”, plantilla *Elegante* (serif), botón “Reservar mesa”.

Cómo trabaja:
1. **Reservaciones:** se registran con nombre, fecha/hora, personas y mesa; estados
   *pendiente, confirmada, sentada, cancelada, no se presentó*. El inicio muestra las de hoy.
   Si pasan **30 min** de la hora sin sentarlos, la reservación pasa sola a *No llegó* (al abrir la
   pantalla y cada 5 min con `php artisan gp:no-shows` desde el programador). La pantalla avisa de las
   que llegan en la próxima hora y resalta las retrasadas. Una mesa puesta **fuera de servicio**
   (Configuración → Mesas, solo dueño/admin) no se puede reservar ni abrir.
2. El **mesero** abre la orden de la mesa y agrega platos; puede mover la orden a otra mesa.
3. Cada plato con “Enviar a cocina” llega a la pantalla **Cocina**, donde el cocinero avanza
   su estado. El mesero ve cuando está listo.
4. El **cajero** cobra con caja abierta (se puede aplicar descuento).
5. **Proveedores → Compras:** al registrar una compra entra el stock de los insumos y se actualiza su costo.

### 🥘 Cantina
**Módulos extra:** clientes con crédito (fiado), proveedores y compras.
**Página pública inicial:** “Menú del día”, plantilla *Fresca*, botón “Encargar comida”.

Cómo trabaja:
1. Venta rápida en mostrador o para llevar desde **Vender**.
2. **Fiado:** se registra al cliente con un **límite de crédito**. Al cobrar se elige
   “Crédito”; si supera su límite, el sistema no deja venderle.
3. Cuando el cliente paga, se registra el abono en **Clientes / Crédito** y baja su deuda.
   El inicio muestra el total de **cuentas por cobrar**. No se puede borrar un cliente con deuda.
4. Compras a proveedores para reponer inventario.

Consejo: cambia cada día los productos visibles del *Menú del día* en **Página pública → Productos**
(o activa/desactiva productos) y la página se actualiza al instante.

### 🍸 Bar
**Módulos extra:** mesas, cuentas abiertas por cliente, barra, proveedores y compras.
**Página pública inicial:** “Carta de bebidas”, plantilla *Nocturna* (oscura), botón “Reservar mesa”.

Cómo trabaja:
1. **Cuentas abiertas:** el mesero abre una cuenta a nombre del cliente (“Juan – barra”)
   o en una mesa y va sumando tragos toda la noche.
2. Cócteles y picadera van a la pantalla **Barra**; cervezas y licores servidos directo no.
3. Al final el cajero cobra la cuenta completa.
4. Inventario de licores y compras a proveedores; alertas de stock bajo.

### 🛒 Punto de venta (tienda / minimarket)
**Módulos extra:** código de barras, clientes con crédito, proveedores y compras.
**Página pública inicial:** “Catálogo”, plantilla *Moderna*, botón “Consultar disponibilidad”.

Cómo trabaja:
1. En **Vender**, escanea el **código de barras** (o búscalo por nombre) y cobra.
2. Inventario estricto: cada venta descuenta stock; alertas de **stock mínimo** en el inicio
   y en los avisos de “Mis negocios”.
3. Venta a crédito a clientes conocidos, con límite.
4. Compras a proveedores que suben el stock y actualizan costos.

En la página pública los productos sin existencias salen como “Agotado”: así los clientes
saben qué hay antes de ir. Si prefieres, desmarca “Mostrar agotados”.

---

## 4b. Marcha, merma y deudas del personal

Reglas que aplican a **todos** los tipos de negocio:

- **Marchar** = terminar de anotar el pedido y mandarlo al elaborador (o entregar el producto al cliente). El **inventario
  se descuenta al marchar**, no al cobrar. La venta directa de mostrador (cobrar al instante) descuenta al cobrar.
  Un producto ya marchado no se puede cambiar ni quitar; si hay un error se anula la orden indicando el motivo.
- **Anular una orden ya marchada** significa que el producto se entregó: es una pérdida del operador. Se le crea una
  **deuda** a su usuario por el valor de lo marchado. Solo el dueño o un administrador pueden *anular sin cargo* (no fue
  culpa del trabajador: queda como merma) o asignar la deuda a otro responsable. Anular antes de marchar no tiene consecuencias.
- **Merma** = producto perdido sin venta (rotura, vencido, dañado, error de preparación, pedido anulado, otro). Se registra
  en Inventario → Merma y descuenta el stock; la merma de una anulación sin cargo no lo descuenta otra vez (ya salió al marchar).
- **Faltantes → deuda:** un faltante de efectivo al cerrar caja se asigna a quien abrió el turno (el administrador puede elegir
  otro responsable); un faltante en un conteo físico de inventario se asigna al responsable que se elija (valorado al precio de venta).
- **Una deuda solo sale del usuario** cuando se **paga en dinero** (en efectivo entra a la caja abierta) o cuando el dueño/administrador
  **valida la reposición material** del producto (vuelve al inventario). El trabajador solo puede *reportar* la recuperación.
  Nadie, salvo el dueño, puede saldar su propia deuda, y no existe “perdonar”. Las deudas se ven en **Deudas** (cada trabajador solo las suyas).
- **Controles añadidos:** solo el dueño agrega, cambia o quita administradores (así un admin no puede crearse un cómplice para saldar
  su deuda); un trabajador con deudas pendientes no se puede quitar del equipo; los pagos por tarjeta/transferencia exigen referencia;
  si ya hubo pagos en dinero no se valida la devolución del producto; solo el dueño/administrador puede dejar una cuenta en cero con
  descuento (se guarda quién aplicó el descuento); cobrar es solo para dueño, administrador y cajero, también al crear una orden con pago.

## 4c. Recetas, insumos y tiempos de preparación (restaurante, bar y cafetería)

- **Insumo** = producto marcado como *insumo* con una **unidad de medida** (u, g, kg, lb, oz, ml, l, cda, cdta, taza). Se compra,
  se cuenta y tiene costo por unidad, pero **no se vende** (no sale en el POS, ni en el código de barras, ni en la página pública).
- **Receta** = los insumos (y cuánto de cada uno) que lleva **una unidad** del producto preparado, más un **tiempo de preparación**
  opcional. Una receta es la **base**; las demás son **variaciones** (por ejemplo "con leche de avena") para resolver un faltante.
  La receta muestra su costo estimado.
- Al **marchar**, el sistema descuenta los **insumos** de la receta base (no el producto preparado). Un faltante de insumos en un
  conteo se valora **al costo** y genera deuda al responsable igual que un producto.
- En **Cocina/Barra**, mientras el producto está *pendiente* o *preparando*, el elaborador puede **cambiar de variación**: los insumos
  de la receta anterior vuelven al inventario y se descuentan los de la nueva (el selector avisa qué insumo falta).
- El **reloj de preparación** arranca al pasar a *preparando*. Al cumplirse el tiempo la pantalla avisa (visual y, si se activa,
  con sonido), pero el producto **solo pasa a listo cuando el elaborador lo marca**.
- **Anular una orden marchada** según el estado del producto en cocina: *pendiente* (no empezado) → los insumos **vuelven** al
  inventario y no se cobra; *preparando* o *listo* → los insumos usados son **merma** (no se descuentan otra vez) y **no se cobra**
  al trabajador; *entregado* o de estante → se cobra como deuda (salvo que el dueño/administrador anule sin cargo).

## 5. Avisos en “Mis negocios”

Para cada negocio donde eres dueño o administrador, la plataforma te muestra:
- **Ventas y órdenes de hoy.**
- ⚠️ Productos con **stock bajo**.
- ⚠️ **Caja abierta desde un día anterior** (olvidaron cerrarla).
- ℹ️ **Reservaciones de hoy** (restaurantes).
- ℹ️ Si aún no has **personalizado la página pública** o no has **creado cuentas para tus trabajadores**.

Cada aviso tiene un enlace directo a la sección donde se resuelve.

---

## 6. Primeros pasos recomendados

1. Crea tu cuenta en la plataforma y luego **＋ Nuevo negocio** → elige el tipo → nombre y moneda.
2. Revisa **Productos**: precios, fotos y descripciones.
3. **Página pública**: elige plantilla y colores, completa contacto y horario y pulsa **Guardar**.
4. **Configuración → Equipo**: crea un usuario para cada trabajador con su rol.
5. Comparte con tus trabajadores **la dirección del negocio** (subdominio o puerto) y su usuario.
6. Comparte con tus clientes la misma dirección (o tu dominio propio): ahí está tu carta.

---

## 7. Sección técnica

### Cómo decide la app qué mostrar
Al cargar, el frontend llama a `GET /api/portal/resolve?host=<host actual>`. El backend
(`PortalController::resolve`) responde:
- `{slug}.PORTAL_DOMAIN` → negocio por **subdominio**;
- host igual a `custom_domain` **verificado** de un negocio → negocio por **dominio propio**;
- puerto igual a `businesses.port` (si `PORTAL_PORTS_ENABLED=true` y distinto del puerto del frontend) → negocio por **puerto**;
- en otro caso → **plataforma principal**.

### Endpoints de la fase 3 (recetas)
`GET/POST recipes`, `PUT/DELETE recipes/{id}` (dueño/admin, módulo cocina), `PUT kitchen/items/{id}/recipe` (cambio de variación);
`products` acepta `is_ingredient` y `unit`; `orders/{id}/cancel` devuelve además `summary` (devueltos / merma / cobrados).

### Endpoints de la fase 2 (marcha, merma, deudas)
`POST orders/{id}/fire`, `POST orders/{id}/cancel` (motivo, responsable, sin cargo), `POST products/{id}/waste`, `GET inventory/waste`,
`GET debts`, `GET debts/summary`, `POST debts/{id}/payments | report-recovery | validate-recovery | reject-recovery`;
`cash/close` devuelve además la deuda creada.

### Endpoints nuevos

| Método y ruta | Quién | Para qué |
|---|---|---|
| `GET /api/portal/resolve?host=` o `?slug=` | público | ¿plataforma o negocio? (por dirección o por ruta `/n/{slug}`) |
| `GET /api/portal/ports` | misma máquina o `X-Portals-Token` | lista slug/puerto (la usa `portals.mjs`) |
| `POST /api/businesses/{slug}/domain/verify` | dueño/admin | comprueba el TXT del dominio propio |
| `GET /api/public/{slug}` | público | página pública: diseño + catálogo filtrado |
| `POST /api/portal/{slug}/login` | público | login en la dirección del negocio (`login` = usuario o correo) |
| `GET /api/overview` | cuenta GesteProduc | ventas de hoy y avisos por negocio |
| `GET/PUT /api/b/{slug}/site` | dueño/admin | leer y guardar el diseño de la página |
| `PUT /api/businesses/{slug}/members/{id}` | dueño/admin | cambiar rol/nombre/contraseña |

`GET /api/businesses`, `POST /api/businesses`, `GET /api/overview` y `DELETE /api/businesses/{slug}`
están protegidos con el middleware `platform`: las cuentas de trabajador reciben 403.
`IdentifyBusiness` además rechaza a un trabajador que intente abrir otro negocio.

### Datos
- **BD central** — `businesses.port`, `businesses.custom_domain`; `users.business_id`
  (null = cuenta GesteProduc, con valor = trabajador de ese negocio), `users.username`
  (único por negocio). El correo es opcional para trabajadores.
- **BD de cada dueño** (todas las tablas llevan `business_id`) — `products.description`, `products.image_url`; el diseño de la
  página se guarda como JSON en `settings` (clave `site`). Valores por defecto por tipo en
  `config/business_types.php` (`site`) y en `App\Services\PublicSite`.

### Configuración (`backend/.env` en local)
```env
PORTAL_DOMAIN=localhost        # en Railway: vacío (sin dominio) o tudominio.com
PORTAL_SCHEME=http             # en Railway: https
PORTAL_FRONTEND_PORT=5173      # en Railway: vacío
PORTAL_PORTS_ENABLED=true      # un puerto por negocio, solo en local
PORTAL_PORT_START=5201
```
Para probar dominios propios en desarrollo agrégalos a `VITE_ALLOWED_HOSTS` (separados por comas)
al arrancar Vite, y al `/etc/hosts` del equipo.

### Desarrollo
```bash
./start.sh
```
Aplica migraciones centrales y de cada dueño (`php artisan tenants:migrate`, y `php artisan gp:consolidate` para pasar BD antiguas por negocio), arranca la API (8010),
`frontend/portals.mjs` (un puerto por negocio, se actualiza solo cada 10 s) y Vite (5173, accesible desde la red local).
Los subdominios `*.localhost` funcionan sin configurar nada en Chrome, Edge y Firefox.

### Producción (Railway)
Guía paso a paso: **[DESPLIEGUE-RAILWAY.md](DESPLIEGUE-RAILWAY.md)**. Un solo contenedor (`Dockerfile` en la raíz)
sirve la API y el frontend en la misma dirección; cada negocio queda en `/n/{slug}`; las BD de los dueños
se crean en el PostgreSQL de Railway (o en archivos SQLite dentro de un volumen). Al arrancar, el contenedor
aplica las migraciones de la BD central y de cada dueño, y pasa a la BD del dueño las BD antiguas por negocio.
