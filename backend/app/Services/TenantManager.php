<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Tenant\Category;
use App\Models\Tenant\DiningTable;
use App\Models\Tenant\Product;
use App\Models\Tenant\Recipe;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use LogicException;
use RuntimeException;

/**
 * Creates, connects to and removes the database of each OWNER account.
 *
 * Every GesteProduc account that creates businesses gets ONE database; all of
 * its businesses live inside it and are told apart by the business_id column
 * (see TenantModel, which filters every query by the business in use). Partners
 * of a business connect to the owner's database but, because of that filter,
 * only ever see the rows of the business they belong to.
 *
 * Driver is chosen by TENANT_DB_DRIVER (sqlite | mysql | pgsql).
 *  - sqlite: one file per owner in storage/app/tenants/owner-{id}.sqlite
 *    (users.db_name keeps only the file name, so the project can be moved).
 *  - mysql/pgsql: one database per owner named {prefix}u{id}. It is created
 *    and dropped with the TENANT_DB_* credentials (CREATE DATABASE privilege)
 *    and used day to day with TENANT_DB_APP_* (no such privilege), falling
 *    back to TENANT_DB_* if those are not set.
 */
class TenantManager
{
    public const CONNECTION = 'tenant';

    /**
     * Tables that hold business data, parents first. Every one has business_id.
     * Used to purge a business and to move legacy per-business databases.
     */
    public const TABLES = [
        'categories', 'dining_tables', 'customers', 'suppliers', 'products',
        'cash_sessions', 'cash_movements', 'orders', 'order_items', 'stock_movements',
        'customer_payments', 'customer_payment_allocations', 'customer_fund_movements', 'reservations', 'purchases', 'purchase_items',
        'wastes', 'staff_debts', 'debt_payments',
        'recipes', 'recipe_items', 'order_item_ingredients', 'shift_findings',
        'order_events',
    ];

    private ?Business $current = null;

    private ?string $connected = null;

    /** The business the current request works on (set by connect()). */
    public function current(): ?Business
    {
        return $this->current;
    }

    /** Fails closed: a query without a business in use must never reach the data. */
    public function currentId(): int
    {
        if (! $this->current) {
            throw new LogicException('No hay un negocio activo: se rechaza la consulta para no mezclar datos.');
        }

        return (int) $this->current->id;
    }

    /** Query builder over the settings of the current business. */
    public function settings()
    {
        return DB::connection(self::CONNECTION)->table('settings')->where('business_id', $this->currentId());
    }

    public function databaseNameFor(int $ownerId, string $driver): string
    {
        if ($driver === 'sqlite') {
            return 'owner-'.$ownerId.'.sqlite';
        }

        // MySQL allows 64 characters, PostgreSQL 63
        return substr(config('tenancy.prefix').'u'.$ownerId, 0, 63);
    }

    /** Absolute path of a SQLite database. */
    public function sqlitePath(string $dbName): string
    {
        $dir = config('tenancy.sqlite_path') ?: storage_path('app/tenants');
        $file = basename($dbName);
        if (! preg_match('/^[a-z0-9_-]+\.sqlite$/i', $file)) {
            throw new RuntimeException('Nombre de base de datos inválido.');
        }

        return $dir.DIRECTORY_SEPARATOR.$file;
    }

    /** Point the "tenant" connection at the owner's database and work on this business. */
    public function connect(Business $business, bool $allowLegacy = false): void
    {
        // its data is still in the old per-business database: serving it from the owner's
        // database would show an empty business (run php artisan gp:consolidate)
        abort_if($business->db_name && ! $allowLegacy, 503, 'Este negocio está pendiente de migración a la nueva base de datos. Inténtalo en unos minutos.');

        $owner = $business->owner;
        if (! $owner || ! $owner->db_name) {
            throw new RuntimeException('El dueño del negocio no tiene base de datos.');
        }

        $this->connectOwner($owner);
        $this->current = $business;
    }

    /** Connects to an owner's database without choosing a business (maintenance only). */
    public function connectOwner(User $owner): void
    {
        $this->current = null; // no business chosen until connect()
        $key = $owner->db_driver.'|'.$owner->db_name;
        if ($this->connected === $key) {
            return;
        }

        $config = $this->connectionConfig($owner->db_driver, $owner->db_name);
        DB::purge(self::CONNECTION);
        Config::set('database.connections.'.self::CONNECTION, $config);
        DB::reconnect(self::CONNECTION);

        $this->connected = $key;
    }

    /** Creates the owner's database the first time (returns true if it was created). */
    public function ensureOwnerDatabase(User $owner): bool
    {
        if ($owner->db_name) {
            return false;
        }

        $driver = config('tenancy.driver');
        $name = $this->databaseNameFor($owner->id, $driver);

        // an empty leftover file (a creation that died before saving users.db_name) is adopted
        $leftover = $driver === 'sqlite' && File::exists($this->sqlitePath($name)) && File::size($this->sqlitePath($name)) === 0;
        if (! $leftover) {
            $this->createDatabase($driver, $name);
        }
        $owner->forceFill(['db_driver' => $driver, 'db_name' => $name])->save();

        return true;
    }

    /** Create the owner's database if needed, migrate the modules and seed demo data. */
    public function provision(Business $business, bool $withDemoData = true): void
    {
        $owner = $business->owner;
        $this->ensureOwnerDatabase($owner);

        $this->migrate($owner);
        $this->connect($business);

        $this->settings()->insert([
            ['business_id' => $business->id, 'key' => 'business_name', 'value' => $business->name],
            ['business_id' => $business->id, 'key' => 'business_type', 'value' => $business->type],
            ['business_id' => $business->id, 'key' => 'currency', 'value' => $business->currency],
        ]);

        if ($withDemoData) {
            $this->seed($business);
        }
    }

    /**
     * Runs the pending migrations on the owner's database: core + the modules of
     * every business the owner has (the tables are shared, so one folder per
     * module is enough however many businesses use it).
     */
    public function migrate(User $owner, bool $connect = true): void
    {
        if ($connect) {
            $this->connectOwner($owner);
        }

        $modules = Business::where('owner_id', $owner->id)->get()
            ->flatMap(fn (Business $b) => $b->modules ?? [])->unique();

        $paths = [database_path('migrations/tenant/core')];
        foreach ($modules as $module) {
            $dir = database_path('migrations/tenant/'.$module);
            if (is_dir($dir)) {
                $paths[] = $dir;
            }
        }

        $exit = Artisan::call('migrate', [
            '--database' => self::CONNECTION,
            '--path' => $paths,
            '--realpath' => true,
            '--force' => true,
        ]);

        if ($exit !== 0) {
            throw new RuntimeException('Tenant migration failed: '.Artisan::output());
        }
    }

    /**
     * Removes a business: deletes its rows from the owner's database and, if it
     * was the owner's last business, drops the owner's database too.
     */
    public function release(Business $business): void
    {
        $owner = $business->owner;

        if ($owner->db_name) {
            try {
                $this->connect($business, allowLegacy: true);
                $this->purgeData($business->id);
            } catch (\Throwable $e) {
                // only a business that never finished provisioning may have nothing to purge;
                // for the rest a failed purge must stop the deletion (no orphan rows left behind)
                if ($business->status !== 'provisioning') {
                    throw $e;
                }
                report($e);
            }

            $others = Business::where('owner_id', $owner->id)->where('id', '!=', $business->id)->exists();
            if (! $others) {
                $this->dropDatabase($owner);
            }
        }

        $this->dropLegacy($business);
        $this->current = null;
    }

    /**
     * Removes the old per-business database of a business (by its db_driver / db_name; the caller may
     * pass a copy taken before db_name was cleared). MySQL/PostgreSQL: DROP DATABASE through the admin
     * connection, which never points at that database (PostgreSQL connects to the maintenance database
     * and cannot drop the one it is connected to). Our own connection to it ("legacy") is closed first:
     * PostgreSQL refuses to drop a database that still has open sessions.
     */
    public function dropLegacy(Business $business): void
    {
        if (! $business->db_name) {
            return;
        }
        $this->assertNotInUse($business);
        if ($business->db_driver === 'sqlite') {
            $path = $this->sqlitePath($business->db_name);
            File::delete([$path, $path.'-wal', $path.'-shm']);

            return;
        }
        $name = $business->db_name;
        if (! in_array($business->db_driver, ['mysql', 'pgsql'], true)) {
            throw new RuntimeException('Motor de base de datos no soportado: '.$business->db_driver);
        }
        if (! preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new RuntimeException("Nombre de base de datos inválido: {$name}");
        }
        if ($business->db_driver === 'pgsql' && $name === config('tenancy.server.maintenance_db', 'postgres')) {
            throw new RuntimeException("No se borra la base de mantenimiento de PostgreSQL ({$name}).");
        }
        if ($this->connected === $business->db_driver.'|'.$name) { // the tenant connection must not be on it either
            DB::purge(self::CONNECTION);
            $this->connected = null;
        }
        DB::purge('legacy');

        try {
            $this->adminConnection($business->db_driver)->statement($business->db_driver === 'mysql'
                ? "DROP DATABASE IF EXISTS `{$name}`"
                : "DROP DATABASE IF EXISTS \"{$name}\"");
        } catch (QueryException $e) {
            // 55006: object_in_use (another session is connected to it)
            if ($business->db_driver === 'pgsql' && (string) $e->getCode() === '55006') {
                throw new RuntimeException("La BD {$name} tiene conexiones abiertas (pg_stat_activity): ciérralas y repite. ".$e->getMessage(), 0, $e);
            }
            throw $e;
        } finally {
            DB::purge('tenant_admin');
        }
    }

    /**
     * An old business database is only dropped when nothing else lives in it: not an owner's database
     * (an old slug like "u3" was named gp_u3, the same as owner #3's database; "owner-3.sqlite" likewise),
     * not one another business still points to, and not the app's central database.
     */
    private function assertNotInUse(Business $business): void
    {
        $driver = $business->db_driver;
        $name = $business->db_name;
        $central = config('database.connections.'.config('database.default'));
        $inUse = User::where('db_driver', $driver)->where('db_name', $name)->exists()
            || Business::where('db_driver', $driver)->where('db_name', $name)
                ->when($business->getKey(), fn ($q, $id) => $q->whereKeyNot($id))->exists()
            || ($driver !== 'sqlite' && ($central['driver'] ?? null) === $driver && ($central['database'] ?? null) === $name);

        if ($inUse) {
            throw new RuntimeException("La BD {$name} ({$driver}) la usa todavía un dueño, otro negocio o la aplicación: no se borra.");
        }
    }

    /** Deletes every row of one business (children first). */
    public function purgeData(int $businessId): void
    {
        $db = DB::connection(self::CONNECTION);
        $db->transaction(function () use ($db, $businessId) {
            foreach (array_reverse(self::TABLES) as $table) {
                if (Schema::connection(self::CONNECTION)->hasTable($table)) {
                    $db->table($table)->where('business_id', $businessId)->delete();
                }
            }
            if (Schema::connection(self::CONNECTION)->hasTable('settings')) {
                $db->table('settings')->where('business_id', $businessId)->delete();
            }
        });
    }

    /** Drops the owner's whole database. */
    public function dropDatabase(User $owner): void
    {
        DB::purge(self::CONNECTION);
        $this->connected = null;
        $this->current = null;

        if ($owner->db_driver === 'sqlite') {
            $path = $this->sqlitePath($owner->db_name);
            File::delete([$path, $path.'-wal', $path.'-shm']);
        } else {
            $name = $owner->db_name;
            if (! preg_match('/^[A-Za-z0-9_]+$/', $name)) {
                throw new RuntimeException('Nombre de base de datos inválido.');
            }
            $admin = $this->adminConnection($owner->db_driver);
            $admin->statement($owner->db_driver === 'mysql'
                ? "DROP DATABASE IF EXISTS `{$name}`"
                : "DROP DATABASE IF EXISTS \"{$name}\"");
        }

        $owner->forceFill(['db_driver' => null, 'db_name' => null])->save();
    }

    /** Connection to an old per-business database (only to move its data out). */
    public function legacyConnection(Business $business): Connection
    {
        Config::set('database.connections.legacy', $this->connectionConfig($business->db_driver, $business->db_name));
        DB::purge('legacy');

        return DB::connection('legacy');
    }

    protected function seed(Business $business): void
    {
        $type = config('business_types.'.$business->type);
        $palette = ['#f59e0b', '#ef4444', '#10b981', '#3b82f6', '#8b5cf6', '#ec4899'];
        $usesKitchen = in_array('kitchen', $business->modules, true);
        $barcode = 7700000000000;
        $i = 0;

        foreach ($type['seed'] ?? [] as $categoryName => $products) {
            $category = Category::create([
                'name' => $categoryName,
                'color' => $palette[$i % count($palette)],
                'position' => $i,
            ]);
            $i++;

            foreach ($products as [$name, $price]) {
                $prepared = $usesKitchen && ! preg_match('/refresco|agua|cerveza|malta|jugo|vino/i', $name);
                Product::create([
                    'category_id' => $category->id,
                    'name' => $name,
                    'price' => $price,
                    'cost' => round($price * 0.4, 2),
                    'stock' => $prepared ? 0 : 50,
                    'min_stock' => $prepared ? 0 : 10,
                    'track_stock' => ! $prepared,
                    'send_to_kitchen' => $prepared,
                    'barcode' => in_array('barcode', $business->modules, true) ? (string) $barcode++ : null,
                ]);
            }
        }

        if ($usesKitchen) {
            $this->seedRecipes($type);
        }

        if (in_array('tables', $business->modules, true)) {
            $count = $business->type === 'restaurante' ? 10 : 6;
            for ($n = 1; $n <= $count; $n++) {
                DiningTable::create([
                    'name' => 'Mesa '.$n,
                    'area' => $n > $count - 2 ? 'Terraza' : 'Salón',
                    'seats' => $n % 3 === 0 ? 6 : 4,
                ]);
            }
        }
    }

    /**
     * Sample inputs and recipes (one with a variation) of the demo prepared products. The products
     * with a recipe take its cost and keep following it (cost_from_recipe).
     */
    protected function seedRecipes(array $type): void
    {
        $ingredients = [];
        foreach ($type['demo_ingredients'] ?? [] as [$name, $unit, $cost, $stock, $minStock]) {
            $ingredients[$name] = Product::create([
                'name' => $name, 'price' => 0, 'cost' => $cost, 'stock' => $stock, 'min_stock' => $minStock,
                'track_stock' => true, 'send_to_kitchen' => false, 'is_ingredient' => true, 'unit' => $unit,
            ]);
        }

        foreach ($type['demo_recipes'] ?? [] as $productName => [$prepMinutes, $recipes]) {
            $product = Product::where('name', $productName)->where('send_to_kitchen', true)->first();
            if (! $product) {
                continue;
            }
            $isDefault = true;
            foreach ($recipes as $recipeName => $lines) {
                $recipe = Recipe::create([
                    'product_id' => $product->id, 'name' => $recipeName, 'is_default' => $isDefault,
                    'prep_minutes' => $isDefault ? $prepMinutes : null,
                ]);
                foreach ($lines as [$ingredientName, $quantity, $unit]) {
                    if (isset($ingredients[$ingredientName])) {
                        $recipe->items()->create(['ingredient_id' => $ingredients[$ingredientName]->id, 'quantity' => $quantity, 'unit' => $unit]);
                    }
                }
                $isDefault = false;
            }
            $product->forceFill(['cost_from_recipe' => true])->save();
            app(RecipeCosting::class)->syncProduct($product->id);
        }
    }

    protected function createDatabase(string $driver, string $name): void
    {
        if ($driver === 'sqlite') {
            $path = $this->sqlitePath($name);
            File::ensureDirectoryExists(dirname($path), 0750);
            if (File::exists($path)) {
                throw new RuntimeException('La base de datos ya existe: '.basename($path));
            }
            File::put($path, '');
            @chmod($path, 0640);

            return;
        }

        if (! preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new RuntimeException('Nombre de base de datos inválido.');
        }

        $admin = $this->adminConnection($driver);
        $admin->statement($driver === 'mysql'
            ? "CREATE DATABASE `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
            : "CREATE DATABASE \"{$name}\" ENCODING 'UTF8'");
    }

    protected function adminConnection(string $driver)
    {
        Config::set('database.connections.tenant_admin', $this->connectionConfig(
            $driver,
            $driver === 'mysql' ? null : config('tenancy.server.maintenance_db', 'postgres'),
            admin: true,
        ));
        DB::purge('tenant_admin');

        return DB::connection('tenant_admin');
    }

    protected function connectionConfig(string $driver, ?string $database, bool $admin = false): array
    {
        if ($driver === 'sqlite') {
            $path = $database ? $this->sqlitePath($database) : null;
            if (! $path || ! File::exists($path)) {
                throw new RuntimeException('La base de datos del negocio no existe.');
            }

            return [
                'driver' => 'sqlite',
                'database' => $path,
                'busy_timeout' => 5000,
                'prefix' => '',
                'foreign_key_constraints' => true,
                'journal_mode' => 'WAL',
            ];
        }

        if (! in_array($driver, ['mysql', 'pgsql'], true)) {
            throw new RuntimeException('Motor de base de datos no soportado: '.$driver);
        }

        $c = config('tenancy.server');
        if (! $admin && config('tenancy.app.username')) {
            $c = [...$c, ...array_filter(config('tenancy.app'), fn ($v) => $v !== null && $v !== '')];
        }

        return [
            'driver' => $driver,
            'host' => $c['host'],
            'port' => $c['port'] ?: ($driver === 'mysql' ? 3306 : 5432),
            'database' => $database,
            'username' => $c['username'],
            'password' => $c['password'],
            'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8',
            'collation' => $driver === 'mysql' ? 'utf8mb4_unicode_ci' : null,
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => $c['sslmode'] ?? 'prefer',
        ];
    }
}
