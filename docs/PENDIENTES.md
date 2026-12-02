# Pendientes y decisiones abiertas

Lista viva de lo que quedó pendiente al cerrar cada fase del refactor. **Quién:** 🤖 = lo hace Claude (código),
🧑 = lo decide o lo hace el dueño del proyecto (decisión de negocio, despliegue, verificación manual).
Estado: ⬜ pendiente · ✅ hecho.

---

## Fase 1 — Una base de datos por dueño

| # | Quién | Estado | Pendiente |
|---|---|---|---|
| 1.1 | 🤖 | ⬜ | Si el proceso muere entre confirmar la copia y borrar `businesses.db_name`, `gp:consolidate` se niega a repetir ("ya tiene datos"). Falta una opción `--finish` (o un marcador) que solo limpie `db_name`. |
| 1.2 | 🤖 | ⬜ | `gp:backup` no respalda las BD viejas de negocios que aún no se pasaron con `gp:consolidate`. |
| 1.3 | 🤖 | ⬜ | `tenants:migrate` ahora recibe el **id del dueño** (antes el slug) y no valida el argumento: validar que sea numérico o aceptar también el slug. |
| 1.4 | 🤖 | ⬜ | `--archive` de `gp:consolidate` solo mueve archivos SQLite; para MySQL/PostgreSQL las BD viejas hay que borrarlas a mano. Documentarlo o automatizarlo. |
| 1.5 | 🧑 | ⬜ | Ejecutar `php artisan gp:consolidate` (primero con `--dry-run`) en cada entorno que tenga datos de la versión "una BD por negocio" (local y producción) y comprobar los datos en pantalla antes de usar `--archive` o borrar las BD viejas. |
| 1.6 | 🧑 | ⬜ | Los archivos `tests/Feature/ExampleTest.php` y `tests/Unit/ExampleTest.php` aparecen borrados en git (no fue una acción deliberada de Claude). Decidir: restaurarlos (`git checkout -- tests/…ExampleTest.php`) o dejarlos borrados y commitear el borrado. |
| 1.7 | 🧑 | ⬜ | Commitear las fases 1 a 3 (nada está commiteado todavía). |

## Fase 2 — Marcha, merma y deudas del personal

| # | Quién | Estado | Pendiente |
|---|---|---|---|
| 2.1 | 🤖 | ⬜ | Las **salidas de efectivo** de caja no guardan quién las hizo (`cash_movements` sin `user_id`) y cualquier cajero puede registrarlas: limita la protección del faltante de caja. Guardar el usuario y, si se decide, exigir aprobación o restringir las salidas. |
| 2.2 | 🤖 | ⬜ | Las notas/cliente/mesa de una orden se pueden editar después de marchar y las ediciones no quedan auditadas (`updated_by`). |
| 2.3 | 🤖 | ⬜ | En el Dashboard, un administrador ve dos avisos con el mismo monto de su propia deuda (el personal y el del negocio). |
| 2.4 | 🤖 | ⬜ | En la pestaña Merma, el pedido anulado se muestra como `#id` interno, no con el código de la orden; y los totales cubren solo los últimos 300 registros (añadir agregados y filtro por fechas). |
| 2.5 | 🤖 | ⬜ | Pagos de deuda por tarjeta/transferencia: hoy solo exigen una referencia escrita; no hay comprobante adjunto ni confirmación del dueño. |
| 2.6 | 🧑 | ✅ | **Descuentos:** hoy un trabajador puede aplicar cualquier descuento salvo dejar la cuenta en cero (eso solo dueño/admin). Decidir si se quiere un tope (por ejemplo 20 %) o aprobación del admin. **Respondido: solo dueño/administrador dan descuentos (aplicado; un trabajador solo conserva el que un admin ya puso).** |
| 2.7 | 🧑 | ✅ | Confirmar las reglas que Claude decidió por su cuenta: (a) la deuda por anular recae en **quien anula**, no en quien creó la orden; (b) las deudas de producto se valoran al **precio de venta**, no al costo; (c) el faltante de caja se carga a **quien abrió el turno** (el admin puede elegir otro); (d) quien tiene una deuda no puede ser quitado del equipo hasta saldarla. **Respondido: la deuda por anular recae en quien anula (confirmado).** |
| 2.8 | 🧑 | ⬜ | Probar a mano en el navegador los flujos nuevos (marchar, anular con deuda, pagar/validar deuda, cierre de caja con faltante, conteo con responsable): hasta ahora solo hay pruebas automáticas de backend y el build del frontend. |
| 2.9 | 🧑 | ⬜ | Ejecutar `php artisan tenants:migrate` (o reiniciar con `./start.sh`) para aplicar las migraciones nuevas en las BD existentes. |

## Fase 3 — Recetas, ingredientes y tiempos de preparación

Hecho en esta fase: insumos con unidad de medida, recetas con variaciones y costo estimado, descuento de insumos al marchar, cambio de
variación en cocina/barra, reloj de preparación con alerta (el producto no pasa a listo solo), y las reglas de anulación según el estado
en cocina (sin empezar → vuelve al inventario; preparando/listo → merma sin cargo; entregado o de estante → deuda del trabajador).

| # | Quién | Estado | Pendiente |
|---|---|---|---|
| 3.1 | 🤖 | ⬜ | **Bitácora de estados de cocina y de cambios de receta** (quién, cuándo, de qué estado a cuál). Hoy un trabajador de cocina puede avanzar un producto a "preparando" y luego ese estado se usa al anular (merma en vez de deuda); como solo se puede avanzar, el riesgo es bajo, pero no queda rastro de quién lo hizo. Idem el cambio de variación (quién y por qué) y avisar al admin de patrones sospechosos (preparar y anular seguido). |
| 3.2 | 🤖 | ⬜ | `GET products` entrega costo, stock y unidad de los insumos a **todos los roles** (cocina, mesero). El costo de los productos ya era visible desde antes; ocultar el costo a los roles que no son dueño/admin. |
| 3.3 | 🤖 | ⬜ | El costo del producto preparado no se enlaza con el costo de su receta (la receta lo calcula pero no se guarda en `products.cost`). Mostrar el costo de la receta en la lista de productos y/o un botón "usar este costo". |
| 3.4 | 🤖 | ⬜ | No hay validación de **insumos suficientes** al marchar: el stock puede quedar negativo (la cocina solo ve avisos ⚠). Decidir si se bloquea, se avisa al admin, o se sugiere la variación. |
| 3.5 | 🤖 | ⬜ | Sin **conversión de unidades**: las cantidades de la receta van en la unidad del insumo (no se mezcla kg con g) y la unidad no se puede cambiar una vez usada en recetas o consumos. |
| 3.6 | 🤖 | ⬜ | Los importes se muestran con 2 decimales: el costo de un insumo en fracciones de centavo (0,0021 por ml) se ve como 0,00 aunque se calcula bien (se guarda con 4 decimales). |
| 3.7 | 🤖 | ⬜ | Los negocios nuevos (restaurante, bar, cafetería) no traen insumos ni recetas de ejemplo; hay que crearlos a mano. |
| 3.8 | 🤖 | ⬜ | Cocina: cambiar de variación, avanzar de estado y anular no comparten el mismo orden de bloqueo (cambio muy improbable de carrera). Bloquear siempre primero la orden. |
| 3.9 | 🤖 | ⬜ | Merma: los totales por motivo muestran solo costo (las cantidades mezclarían unidades); la API podría agrupar por motivo y unidad. |
| 3.10 | 🧑 | ✅ | **Laravel Boost:** el `backend/CLAUDE.md` pide instalar `laravel/boost` (`composer require laravel/boost --dev` + `php artisan boost:install`). El sistema de permisos bloqueó la instalación automática. Decidir si se instala (y darle permiso a Claude para hacerlo) o si se elimina esa instrucción del `CLAUDE.md`. **Respondido: se dio permiso; Laravel Boost quedó instalado (composer + boost:install).** |
| 3.11 | 🧑 | ✅ | Confirmar la interpretación de las reglas de anulación: (a) **"listo" cuenta como "preparando o más avanzado"** → merma sin cargo; solo **"entregado"** (o producto de estante) se cobra al trabajador; (b) en cocina los estados **solo avanzan** y solo dueño/admin pueden retroceder uno; (c) solo cocina, administrador y dueño pueden cambiar de variación; (d) los faltantes de insumos en un conteo se valoran **al costo**. **Respondido: "listo" = merma sin cargo (confirmado). Se mantienen las demás reglas.** |
| 3.12 | 🧑 | ⬜ | Probar a mano en el navegador: crear insumos, una receta con variación, marchar, cambiar de variación en cocina, ver el cronómetro, anular en cada estado. |
| 3.13 | 🧑 | ⬜ | Ejecutar `php artisan tenants:migrate` (o `./start.sh`): hay migraciones nuevas (0007 a 0009; la 0009 cambia el costo de productos a 4 decimales). |

## Fase 4 — Órdenes guardadas, conteo por turno, crédito de clientes y reservaciones

Hecho en esta fase:
- **4.1** Cantina y punto de venta ahora tienen la pantalla **Órdenes** (módulo `orders`, también para los negocios ya creados); el POS avisa
  al salir con productos sin guardar y muestra "Guardadas (N)".
- **4.2** **Cierre de turno** con conteo de inventario a ciegas: lo que falta sin justificar es deuda con **plazo de devolución material**;
  una orden marchada y sin cobrar es pérdida del responsable (el admin puede dejarla para el siguiente turno); una orden **sin marchar**
  exige la explicación del trabajador y el admin/dueño decide si aplica la deuda (pantalla Deudas → "Cierres de turno por revisar").
- **4.3** **Crédito:** lo marchado a un cliente registrado queda como **su deuda** al instante, dentro de su límite; en Clientes/Crédito la deuda
  abre un modal con productos, valor de cada uno, total y botón **Cobrar** (lleva al POS con el cobro abierto).
- **4.4** Las **reservaciones retienen la mesa** (desde 45 min antes hasta 30 min después), no se pueden solapar (90 min por reservación) y
  se "sientan" desde Reservaciones u Órdenes.

| # | Quién | Estado | Pendiente |
|---|---|---|---|
| 4.5 | 🧑 | ✅ | **"Fondo" del cliente** = saldo a favor (prepago) que asigna el admin. Respondido: se implementó (Clientes → Fondo; las compras lo consumen primero y lo que sobra es deuda; método de pago "Saldo a favor"). |
| 4.6 | 🧑 | ✅ | **Límite 0** = **sin crédito**. Respondido y aplicado. Los clientes que ya existían con límite 0 dejan de poder fiar hasta que se les asigne un límite. |
| 4.7 | 🧑 | ✅ | **Plazo vencido:** respondido → aviso al dueño en "Mis negocios" (además de la etiqueta "Vencida"). |
| 4.8 | 🧑 | ✅ | Reglas del cierre confirmadas (conteo obligatorio de todos los productos, a ciegas). Reglas del cierre que Claude fijó: conteo obligatorio de **todos** los productos con control de inventario y a ciegas; plazo por defecto **3 días** (el admin lo cambia de 1 a 60); orden marchada sin cobrar = deuda de quien abrió el turno (el admin puede asignar a otro); órdenes a crédito de clientes pasan solas al siguiente turno; solo dueño/admin pueden omitir el conteo o dejar órdenes para el siguiente turno. |
| 4.9 | 🧑 | ⬜ | Confirmar las ventanas de reservación (retiene 45 min antes y 30 min después; 90 min por reservación). Hoy son constantes del código. |
| 4.10 | 🤖 | ⬜ | Con catálogos grandes, contar **todos** los productos al cerrar es pesado: contar por categoría, por muestreo, o con lector de código de barras. |
| 4.11 | 🤖 | ⬜ | El carrito del POS **no se guarda solo**: si se recarga o se cierra la pestaña sin guardar, se pierde (solo hay aviso al salir). Guardar borradores en el navegador. |
| 4.12 | 🤖 | ⬜ | Reservaciones: no hay paso automático a "No llegó" cuando se pasa la tolerancia, ni avisos; el campo manual `status` de la mesa se ignora. |
| 4.13 | 🤖 | ⬜ | Un abono a la deuda de un cliente reduce el saldo total, no una orden concreta; para cobrar un pedido específico hay que hacerlo desde el POS. |
| 4.14 | 🤖 | ⬜ | Conciliación del cierre: cuando una devolución o compra ocurre entre el último conteo y el cierre se muestra en "otros movimientos"; falta un reporte histórico de cierres con su conciliación (hoy solo se ve al cerrar). |
| 4.15 | 🧑 | ⬜ | Probar a mano: orden guardada en cantina, pedido marchado a un cliente con crédito y cobrarlo, reservación que retiene la mesa, un cierre de turno con faltante / orden sin marchar / orden marchada sin cobrar. |
| 4.16 | 🧑 | ⬜ | Ejecutar `php artisan migrate` y `php artisan tenants:migrate` (o `./start.sh`): migraciones nuevas (central: módulo `orders` para cantinas/puntos de venta; por dueño: 0010). |
