<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Services\TenantManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Moves the data of the old per-business databases into the database of each
 * owner (one database per owner, businesses told apart by business_id).
 *
 * Safe to run any number of times: a business is only processed while it still
 * points to its old database (businesses.db_name), and its rows are copied in a
 * single transaction. The old database is left untouched unless --archive is given.
 *
 * Ids are renumbered (every old database started at 1) and the foreign keys
 * between tables are remapped.
 */
class ConsolidateDatabases extends Command
{
    protected $signature = 'gp:consolidate {slug? : Solo este negocio} {--dry-run : Copia y deshace, sin guardar nada} {--archive : Mueve la BD vieja a storage/app/tenants/legacy}';

    protected $description = 'Pasa los datos de las BD por negocio a la BD de cada dueño';

    /** Foreign keys that must follow the new ids: table => [column => parent table]. */
    private const FOREIGN_KEYS = [
        'products' => ['category_id' => 'categories'],
        'cash_movements' => ['cash_session_id' => 'cash_sessions'],
        'orders' => ['table_id' => 'dining_tables', 'customer_id' => 'customers', 'cash_session_id' => 'cash_sessions'],
        'order_items' => ['order_id' => 'orders', 'product_id' => 'products'],
        'stock_movements' => ['product_id' => 'products'],
        'customer_payments' => ['customer_id' => 'customers'],
        'reservations' => ['table_id' => 'dining_tables'],
        'purchases' => ['supplier_id' => 'suppliers'],
        'purchase_items' => ['purchase_id' => 'purchases', 'product_id' => 'products'],
    ];

    public function handle(TenantManager $tenants): int
    {
        $query = Business::whereNotNull('db_name');
        if ($slug = $this->argument('slug')) {
            $query->where('slug', $slug);
        }
        $businesses = $query->get();
        if ($businesses->isEmpty()) {
            $this->info('Nada que pasar: ningún negocio usa una base de datos propia.');

            return self::SUCCESS;
        }

        $failed = 0;
        foreach ($businesses as $business) {
            try {
                $counts = $this->consolidate($tenants, $business);
                $this->line(sprintf('✔ %s → BD del dueño #%d (%d filas)%s', $business->slug, $business->owner_id,
                    array_sum($counts), $this->option('dry-run') ? ' [simulación]' : ''));
            } catch (Throwable $e) {
                $failed++;
                $this->error("✘ {$business->slug}: ".$e->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** Rewrites the ids stored in the public page design (hidden / featured products, hidden categories). */
    private function remapSite(?string $json, array $maps): ?string
    {
        $site = $json ? json_decode($json, true) : null;
        if (! is_array($site)) {
            return $json;
        }
        foreach (['hidden_products' => 'products', 'featured' => 'products', 'hidden_categories' => 'categories'] as $key => $table) {
            if (isset($site[$key]) && is_array($site[$key])) {
                $site[$key] = array_values(array_filter(array_map(fn ($id) => $maps[$table][$id] ?? null, $site[$key])));
            }
        }

        return json_encode($site, JSON_UNESCAPED_UNICODE);
    }

    /** @return array<string,int> rows copied per table */
    private function consolidate(TenantManager $tenants, Business $business): array
    {
        $owner = $business->owner;
        $legacy = $tenants->legacyConnection($business);
        $legacyPath = $business->db_driver === 'sqlite' ? $tenants->sqlitePath($business->db_name) : null;

        // one run per business at a time (cron + manual run, two containers…)
        $lock = Cache::lock('consolidate-'.$business->id, 3600);
        if (! $lock->get()) {
            throw new \RuntimeException('Ya hay otra ejecución pasando este negocio.');
        }

        try {
            return $this->copy($tenants, $business, $owner, $legacy, $legacyPath);
        } finally {
            $lock->release();
        }
    }

    private function copy(TenantManager $tenants, Business $business, $owner, $legacy, ?string $legacyPath): array
    {
        $createdOwnerDb = $tenants->ensureOwnerDatabase($owner);
        $tenants->migrate($owner);
        $tenants->connect($business, allowLegacy: true);
        $target = DB::connection(TenantManager::CONNECTION);

        $counts = [];
        $maps = [];

        $target->beginTransaction();
        try {
            // checked inside the transaction so a concurrent run cannot slip past it
            foreach (['products', 'orders', 'customers', 'cash_sessions', 'settings'] as $table) {
                if ($target->table($table)->where('business_id', $business->id)->exists()) {
                    throw new \RuntimeException('El negocio ya tiene datos en la BD del dueño; revisa antes de repetir.');
                }
            }

            foreach (TenantManager::TABLES as $table) {
                if (! $legacy->getSchemaBuilder()->hasTable($table)) {
                    continue; // module not installed in this business
                }
                $counts[$table] = 0;
                $maps[$table] = [];
                $fks = self::FOREIGN_KEYS[$table] ?? [];

                foreach ($legacy->table($table)->orderBy('id')->get() as $row) {
                    $data = (array) $row;
                    $oldId = $data['id'];
                    unset($data['id']);
                    $data['business_id'] = $business->id;
                    foreach ($fks as $column => $parent) {
                        if (array_key_exists($column, $data) && $data[$column] !== null) {
                            $data[$column] = $maps[$parent][$data[$column]] ?? null;
                        }
                    }
                    $maps[$table][$oldId] = $target->table($table)->insertGetId($data);
                    $counts[$table]++;
                }
            }

            // old databases deducted inventory when paid and had no "marcha": same backfill as migration 0007
            if (isset($counts['order_items'])) {
                $target->table('order_items')->where('business_id', $business->id)->whereNull('fired_at')
                    ->whereIn('order_id', $target->table('orders')->where('business_id', $business->id)->where('status', 'paid')->select('id'))
                    ->update(['fired_at' => $target->raw('created_at'), 'stock_deducted' => true]);
                $target->table('order_items')->where('business_id', $business->id)->whereNull('fired_at')
                    ->whereIn('kitchen_status', ['pending', 'preparing', 'ready', 'served'])
                    ->whereIn('order_id', $target->table('orders')->where('business_id', $business->id)->where('status', 'open')->select('id'))
                    ->update(['fired_at' => $target->raw('created_at')]);
            }

            // settings (key/value, no id). The public page design stores product and category
            // ids, which were renumbered above: translate them.
            foreach ($legacy->table('settings')->get() as $row) {
                $value = $row->key === 'site' ? $this->remapSite($row->value, $maps) : $row->value;
                $target->table('settings')->insert(['business_id' => $business->id, 'key' => $row->key, 'value' => $value]);
            }

            if ($this->option('dry-run')) {
                $target->rollBack();
                if ($createdOwnerDb) { // a simulation leaves nothing behind
                    $tenants->dropDatabase($owner);
                }

                return $counts;
            }
            $target->commit();
        } catch (Throwable $e) {
            $target->rollBack();
            throw $e;
        }

        $business->forceFill(['db_driver' => $owner->db_driver, 'db_name' => null])->save();

        if ($legacyPath && $this->option('archive')) {
            DB::purge('legacy');
            $dir = dirname($legacyPath).'/legacy';
            File::ensureDirectoryExists($dir, 0750);
            File::move($legacyPath, $dir.'/'.basename($legacyPath));
            File::delete([$legacyPath.'-wal', $legacyPath.'-shm']);
        }

        return $counts;
    }
}
