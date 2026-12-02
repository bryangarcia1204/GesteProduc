<?php

/*
|--------------------------------------------------------------------------
| Business types catalog
|--------------------------------------------------------------------------
| Each type defines:
|  - modules: features enabled in the UI/API. Each module may have its own
|    migration folder in database/migrations/tenant/{module}. The "core"
|    folder is always migrated.
|  - seed: demo categories/products loaded into the new dedicated database.
|  - site: defaults of the public page (menu / catalog) the owner can redesign:
|    heading = title of the product section, template = initial look,
|    cta = main call-to-action button on the page.
|
| Available modules:
|  pos          Quick sale (always on)
|  products     Catalog, categories (always on)
|  inventory    Stock movements and alerts (always on)
|  cash         Cash register shifts (always on)
|  reports      Sales reports (always on)
|  tables       Floor plan with tables
|  orders       Open orders / tickets (table, counter, delivery)
|  kitchen      Kitchen display (KDS)
|  reservations Reservations
|  tabs         Open tabs by customer name (bar)
|  customers    Customers with credit (on account)
|  suppliers    Suppliers and purchases (restocking)
*/

$core = ['pos', 'products', 'inventory', 'cash', 'reports'];

return [

    'cafeteria' => [
        'label' => 'Cafetería',
        'description' => 'Venta rápida en mostrador, pedidos para llevar, mesas y barra de preparación.',
        'icon' => '☕',
        'color' => '#b45309',
        'modules' => [...$core, 'tables', 'orders', 'kitchen'],
        'kitchen_label' => 'Barra',
        'site' => ['heading' => 'Nuestra carta', 'template' => 'clasica', 'tagline' => 'Café recién hecho todos los días', 'cta' => 'Pide por WhatsApp'],
        'seed' => [
            'Cafés' => [['Espresso', 1.5], ['Americano', 1.8], ['Cappuccino', 2.5], ['Latte', 2.8], ['Mocaccino', 3.0]],
            'Bebidas frías' => [['Frappé', 3.5], ['Té helado', 2.0], ['Jugo natural', 2.5]],
            'Repostería' => [['Croissant', 1.8], ['Muffin', 2.0], ['Cheesecake', 3.5], ['Galletas', 1.0]],
            'Sándwiches' => [['Sándwich mixto', 3.5], ['Bagel', 3.0]],
        ],
    ],

    'restaurante' => [
        'label' => 'Restaurante',
        'description' => 'Mesas, comandas a cocina, reservaciones, control de insumos y proveedores.',
        'icon' => '🍽️',
        'color' => '#b91c1c',
        'modules' => [...$core, 'tables', 'orders', 'kitchen', 'reservations', 'suppliers'],
        'kitchen_label' => 'Cocina',
        'site' => ['heading' => 'Carta', 'template' => 'elegante', 'tagline' => 'Cocina casera con ingredientes frescos', 'cta' => 'Reservar mesa'],
        'seed' => [
            'Entradas' => [['Sopa del día', 4.0], ['Ensalada César', 6.5], ['Tostones', 3.0]],
            'Platos fuertes' => [['Filete de res', 15.0], ['Pollo a la plancha', 10.0], ['Pescado frito', 12.0], ['Pasta Alfredo', 9.0]],
            'Postres' => [['Flan', 3.0], ['Helado', 2.5]],
            'Bebidas' => [['Refresco', 1.5], ['Agua', 1.0], ['Cerveza', 2.5], ['Copa de vino', 5.0]],
        ],
    ],

    'cantina' => [
        'label' => 'Cantina',
        'description' => 'Venta rápida, cuentas fiadas a clientes frecuentes, inventario y compras.',
        'icon' => '🥘',
        'color' => '#15803d',
        'modules' => [...$core, 'orders', 'customers', 'suppliers'],
        'kitchen_label' => 'Cocina',
        'site' => ['heading' => 'Menú del día', 'template' => 'fresca', 'tagline' => 'Comida rica y a buen precio', 'cta' => 'Encargar comida'],
        'seed' => [
            'Comida' => [['Almuerzo del día', 5.0], ['Pan con lechón', 3.0], ['Pizza', 2.5], ['Arroz con pollo', 4.5]],
            'Bebidas' => [['Refresco', 1.0], ['Malta', 1.2], ['Cerveza', 1.8], ['Café', 0.5]],
            'Snacks' => [['Papas fritas', 1.0], ['Maní', 0.5]],
        ],
    ],

    'bar' => [
        'label' => 'Bar',
        'description' => 'Cuentas abiertas por cliente, mesas, barra de preparación e inventario de licores.',
        'icon' => '🍸',
        'color' => '#7c3aed',
        'modules' => [...$core, 'tables', 'orders', 'kitchen', 'tabs', 'suppliers'],
        'kitchen_label' => 'Barra',
        'site' => ['heading' => 'Carta de bebidas', 'template' => 'nocturna', 'tagline' => 'Cócteles, música y buen ambiente', 'cta' => 'Reservar mesa'],
        'seed' => [
            'Cócteles' => [['Mojito', 5.0], ['Daiquirí', 5.0], ['Piña colada', 6.0], ['Cuba libre', 4.5], ['Margarita', 6.0]],
            'Cervezas' => [['Cerveza nacional', 2.5], ['Cerveza importada', 4.0]],
            'Licores' => [['Shot de ron', 3.0], ['Whisky', 6.0], ['Tequila', 4.0]],
            'Picadera' => [['Tabla de quesos', 8.0], ['Alitas', 7.0], ['Nachos', 5.5]],
        ],
    ],

    'punto_venta' => [
        'label' => 'Punto de venta',
        'description' => 'Tienda/minimarket: código de barras, inventario, clientes a crédito y compras a proveedores.',
        'icon' => '🛒',
        'color' => '#1d4ed8',
        'modules' => [...$core, 'orders', 'customers', 'suppliers', 'barcode'],
        'kitchen_label' => null,
        'site' => ['heading' => 'Catálogo', 'template' => 'moderna', 'tagline' => 'Todo lo que necesitas, cerca de ti', 'cta' => 'Consultar disponibilidad'],
        'seed' => [
            'Abarrotes' => [['Arroz 1kg', 1.2], ['Frijoles 1kg', 1.8], ['Aceite 1L', 3.0], ['Azúcar 1kg', 1.1]],
            'Bebidas' => [['Agua 1.5L', 0.9], ['Refresco 2L', 2.0], ['Jugo 1L', 1.5]],
            'Limpieza' => [['Detergente', 2.5], ['Jabón', 0.8], ['Cloro', 1.2]],
            'Higiene' => [['Pasta dental', 1.5], ['Papel higiénico x4', 2.2]],
        ],
    ],

];
