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
|  - demo_ingredients / demo_recipes (only types with the kitchen module):
|    sample inputs [name, unit, cost per unit, stock, min stock] and recipes of
|    the demo prepared products: product => [prep_minutes, recipes], where the
|    first recipe is the default one and the rest are variations. Recipe lines
|    are [ingredient, quantity, unit] and may use another unit of the same
|    family as the ingredient (g of an input bought by kg).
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
        'demo_ingredients' => [
            ['Café en grano', 'kg', 18.0, 5, 1],
            ['Leche', 'l', 1.2, 20, 5],
            ['Leche de avena', 'l', 2.8, 6, 2],
            ['Chocolate en polvo', 'kg', 9.0, 2, 0.5],
            ['Azúcar', 'kg', 1.1, 5, 1],
        ],
        'demo_recipes' => [
            'Espresso' => [2, ['Receta base' => [['Café en grano', 9, 'g']]]],
            'Americano' => [3, ['Receta base' => [['Café en grano', 9, 'g']]]],
            'Cappuccino' => [4, ['Receta base' => [['Café en grano', 18, 'g'], ['Leche', 150, 'ml']]]],
            'Latte' => [4, [
                'Receta base' => [['Café en grano', 18, 'g'], ['Leche', 200, 'ml']],
                'Con leche de avena' => [['Café en grano', 18, 'g'], ['Leche de avena', 200, 'ml']],
            ]],
            'Mocaccino' => [5, ['Receta base' => [['Café en grano', 18, 'g'], ['Leche', 150, 'ml'], ['Chocolate en polvo', 20, 'g'], ['Azúcar', 10, 'g']]]],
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
        'demo_ingredients' => [
            ['Pechuga de pollo', 'kg', 6.5, 10, 2],
            ['Arroz', 'kg', 1.2, 20, 5],
            ['Papas', 'kg', 0.9, 20, 5],
            ['Pasta seca', 'kg', 2.0, 10, 2],
            ['Crema de leche', 'l', 4.0, 5, 1],
            ['Queso parmesano', 'kg', 18.0, 2, 0.5],
            ['Mantequilla', 'kg', 8.0, 3, 0.5],
            ['Ajo', 'kg', 4.0, 1, 0.2],
        ],
        'demo_recipes' => [
            'Pollo a la plancha' => [15, [
                'Receta base' => [['Pechuga de pollo', 250, 'g'], ['Arroz', 120, 'g'], ['Mantequilla', 10, 'g'], ['Ajo', 5, 'g']],
                'Con papas' => [['Pechuga de pollo', 250, 'g'], ['Papas', 200, 'g'], ['Mantequilla', 10, 'g'], ['Ajo', 5, 'g']],
            ]],
            'Pasta Alfredo' => [12, ['Receta base' => [['Pasta seca', 120, 'g'], ['Crema de leche', 150, 'ml'], ['Queso parmesano', 30, 'g'], ['Mantequilla', 15, 'g'], ['Ajo', 5, 'g']]]],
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
        'demo_ingredients' => [
            ['Ron blanco', 'l', 12.0, 6, 2],
            ['Ron añejo', 'l', 16.0, 4, 1],
            ['Tequila blanco', 'l', 20.0, 3, 1],
            ['Triple sec', 'l', 15.0, 2, 0.5],
            ['Crema de coco', 'l', 6.0, 3, 1],
            ['Jugo de piña', 'l', 2.0, 6, 2],
            ['Refresco de cola', 'l', 1.5, 12, 3],
            ['Soda', 'l', 1.0, 12, 3],
            ['Limón', 'u', 0.1, 100, 20],
            ['Hierbabuena', 'kg', 20.0, 0.5, 0.1],
            ['Azúcar', 'kg', 1.1, 5, 1],
            ['Hielo', 'kg', 0.5, 30, 10],
        ],
        'demo_recipes' => [
            'Mojito' => [4, [
                'Receta base' => [['Ron blanco', 50, 'ml'], ['Limón', 1, 'u'], ['Azúcar', 15, 'g'], ['Hierbabuena', 5, 'g'], ['Soda', 100, 'ml'], ['Hielo', 150, 'g']],
                'Con ron añejo' => [['Ron añejo', 50, 'ml'], ['Limón', 1, 'u'], ['Azúcar', 15, 'g'], ['Hierbabuena', 5, 'g'], ['Soda', 100, 'ml'], ['Hielo', 150, 'g']],
            ]],
            'Daiquirí' => [4, ['Receta base' => [['Ron blanco', 60, 'ml'], ['Limón', 1, 'u'], ['Azúcar', 15, 'g'], ['Hielo', 150, 'g']]]],
            'Cuba libre' => [2, ['Receta base' => [['Ron añejo', 50, 'ml'], ['Refresco de cola', 150, 'ml'], ['Limón', 0.5, 'u'], ['Hielo', 150, 'g']]]],
            'Piña colada' => [5, ['Receta base' => [['Ron blanco', 50, 'ml'], ['Crema de coco', 60, 'ml'], ['Jugo de piña', 120, 'ml'], ['Hielo', 150, 'g']]]],
            'Margarita' => [4, ['Receta base' => [['Tequila blanco', 50, 'ml'], ['Triple sec', 25, 'ml'], ['Limón', 1, 'u'], ['Hielo', 100, 'g']]]],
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
