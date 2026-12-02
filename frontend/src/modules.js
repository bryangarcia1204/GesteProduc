/**
 * Navigation built from the modules each business type enables.
 * `module` = required module, `roles` = roles that see the entry.
 */
export const ALL = ['owner', 'admin', 'cajero', 'mesero', 'cocina']
const ADMIN = ['owner', 'admin']
const SELL = ['owner', 'admin', 'cajero', 'mesero']
const CASH = ['owner', 'admin', 'cajero']

export const NAV = [
  { name: 'dashboard', label: 'Inicio', icon: '📊', roles: ALL },
  { name: 'pos', label: 'Vender', icon: '🧾', module: 'pos', roles: SELL },
  { name: 'orders', label: (b) => (b.has('tables') ? 'Mesas y órdenes' : b.has('tabs') ? 'Cuentas abiertas' : 'Órdenes'), icon: '🪑', module: 'orders', roles: SELL },
  { name: 'kitchen', label: (b) => b.kitchenLabel, icon: '👨‍🍳', module: 'kitchen', roles: ALL },
  { name: 'reservations', label: 'Reservaciones', icon: '📅', module: 'reservations', roles: SELL },
  { name: 'customers', label: 'Clientes / Crédito', icon: '👥', module: 'customers', roles: SELL },
  { name: 'cash', label: 'Caja', icon: '💵', module: 'cash', roles: CASH },
  { name: 'debts', label: 'Deudas', icon: '⚖️', roles: ALL },
  { name: 'products', label: 'Productos', icon: '📦', module: 'products', roles: ADMIN },
  { name: 'inventory', label: 'Inventario', icon: '🏷️', module: 'inventory', roles: ADMIN },
  { name: 'suppliers', label: 'Proveedores / Compras', icon: '🚚', module: 'suppliers', roles: ADMIN },
  { name: 'site', label: (b) => `Página pública · ${b.current?.type === 'punto_venta' ? 'Catálogo' : 'Carta'}`, icon: '🌐', roles: ADMIN },
  { name: 'reports', label: 'Reportes', icon: '📈', module: 'reports', roles: ADMIN },
  { name: 'settings', label: 'Configuración', icon: '⚙️', roles: ADMIN },
]

export const MODULE_LABELS = {
  pos: 'Punto de venta', products: 'Productos', inventory: 'Inventario', cash: 'Caja',
  reports: 'Reportes', tables: 'Mesas', orders: 'Órdenes', kitchen: 'Cocina / Barra',
  reservations: 'Reservaciones', tabs: 'Cuentas abiertas', customers: 'Clientes y crédito',
  suppliers: 'Proveedores', barcode: 'Código de barras',
}

export const ORDER_TYPES = { counter: 'Mostrador', table: 'Mesa', tab: 'Cuenta', delivery: 'Para llevar' }
export const PAY_METHODS = { cash: 'Efectivo', card: 'Tarjeta', transfer: 'Transferencia', credit: 'Crédito', fund: 'Saldo a favor' }
export const ROLES = { owner: 'Dueño', admin: 'Administrador', cajero: 'Cajero', mesero: 'Mesero', cocina: 'Cocina' }
