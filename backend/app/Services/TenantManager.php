<?php

namespace App\Services;

use App\Models\Business;
use App\Models\Tenant\Category;
use App\Models\Tenant\DiningTable;
use App\Models\Tenant\Product;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Creates, connects to and removes the dedicated database of each business.
 *
 * Driver is chosen by TENANT_DB_DRIVER (sqlite | mysql | pgsql).
 *  - sqlite: one file per business in storage/app/tenants/{slug}.sqlite
 *    (db_name keeps only the file name, so the project can be moved).
 *  - mysql/pgsql: one database per business named {prefix}{slug}. It is
 *    created and dropped with the TENANT_DB_* credentials (CREATE DATABASE
 *    privilege) and used day to day with TENANT_DB_APP_* (no such privilege),
 *    falling back to TENANT_DB_* if those are not set.
 */
class TenantManager
{
    public const CONNECTION = 'tenant';

    public function databaseNameFor(string $slug, string $driver): string
    {
        if ($driver === 'sqlite') {
            return $slug.'.sqlite';
        }

        // MySQL allows 64 characters, PostgreSQL 63
        return substr(config('tenancy.prefix').str_replace('-', '_', $slug), 0, 63);
    }

    /** Absolute path of a SQLite business database (old rows may hold one already). */
    public function sqlitePath(string $dbName): string
    {
        $dir = storage_path('app/tenants');
        $file = basename($dbName);
        if (! preg_match('/^[a-z0-9_-]+\.sqlite$/i', $file)) {
            throw new RuntimeException('Nombre de base de datos inválido.');
        }

        return $dir.DIRECTORY_SEPARATOR.$file;
    }

    /** Point the "tenant" connection at the given business database. */
    public function connect(Business $business): void
    {
        $config = $this->connectionConfig($business->db_driver, $business->db_name);

        DB::purge(self::CONNECTION);
        Config::set('database.connections.'.self::CONNECTION, $config);
        DB::reconnect(self::CONNECTION);
    }

    /** Create the database, migrate the modules of its type and seed demo data. */
    public function provision(Business $business, bool $withDemoData = true): void
    {
        $this->createDatabase($business->db_driver, $business->db_name);
        $this->connect($business);

        $this->migrate($business, false);

        DB::connection(self::CONNECTION)->table('settings')->insert([
            ['key' => 'business_name', 'value' => $business->name],
            ['key' => 'business_type', 'value' => $business->type],
            ['key' => 'currency', 'value' => $business->currency],
        ]);

        if ($withDemoData) {
            $this->seed($business);
        }
    }

    /** Runs the pending migrations of core + the business' modules. */
    public function migrate(Business $business, bool $connect = true): void
    {
        if ($connect) {
            $this->connect($business);
        }

        $paths = [database_path('migrations/tenant/core')];
        foreach ($business->modules as $module) {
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

    public function drop(Business $business): void
    {
        DB::purge(self::CONNECTION);

        if ($business->db_driver === 'sqlite') {
            $path = $this->sqlitePath($business->db_name);
            File::delete([$path, $path.'-wal', $path.'-shm']);
            return;
        }

        $name = $business->db_name;
        if (! preg_match('/^[A-Za-z0-9_]+$/', $name)) {
            throw new RuntimeException('Nombre de base de datos inválido.');
        }
        $admin = $this->adminConnection($business->db_driver);
        $admin->statement($business->db_driver === 'mysql'
            ? "DROP DATABASE IF EXISTS `{$name}`"
            : "DROP DATABASE IF EXISTS \"{$name}\"");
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
