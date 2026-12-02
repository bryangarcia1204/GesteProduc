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
 * single transaction. Before that transaction is committed the row count of every
 * table is compared with the old database (a mismatch rolls the copy back), and
 * only then is businesses.db_name cleared.
 *
 * If a run died after the copy was committed but before db_name was cleared, the
 * next run finds the data already there: when every count matches it only
 * completes the move (same as --finish); otherwise it stops so someone can look.
 *
 * The old database is left untouched unless:
 *  --archive      SQLite only: moves the file to storage/app/tenants/legacy.
 *  --drop-legacy  any engine: deletes the old database (MySQL/PostgreSQL: DROP DATABASE)
 *                 once the copy is verified. Asks for confirmation per business unless
 *                 --force is given. Take a gp:backup first.
 *
 * Ids are renumbered (every old database started at 1) and the foreign keys
 * between tables are remapped.
 */
class ConsolidateDatabases extends Command
{
    protected $signature = 'gp:consolidate {slug? : Solo este negocio}
        {--dry-run : Copia y deshace, sin guardar nada}
        {--finish : No copia: solo completa un paso que se cortó (los datos ya están en la BD del dueño y los conteos coinciden)}
        {--archive : SQLite: mueve el archivo viejo a storage/app/tenants/legacy (en MySQL/PostgreSQL no hace nada: usa --drop-legacy)}
        {--drop-legacy : Borra la BD vieja (archivo SQLite o DROP DATABASE en MySQL/PostgreSQL) después de verificar la copia}
        {--force : No pide confirmación antes de borrar con --drop-legacy}';

    protected $description = 'Pasa los datos de las BD por negocio a la BD de cada dueño';

    protected $help = 'Copia cada negocio que aún usa su BD propia (businesses.db_name) a la BD de su dueño, compara los conteos de filas '
        .'de cada tabla y solo entonces deja de usar la BD vieja. Si el proceso se cortó tras copiar, al repetirlo (o con --finish) '
        .'solo se completa el paso si los conteos coinciden. La BD vieja se conserva salvo --archive (SQLite: la mueve a '
        .'storage/app/tenants/legacy) o --drop-legacy (cualquier motor: la borra; pide confirmación salvo --force). '
        .'Haz antes un php artisan gp:backup: también respalda las BD viejas que aún no se pasaron.';

    /** The current business was already copied by an earlier run: only the last step was done. */
    private bool $onlyFinished = false;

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
                $this->onlyFinished = false;
                $counts = $this->consolidate($tenants, $business);
                $this->line(sprintf('✔ %s → BD del dueño #%d (%d filas)%s%s', $business->slug, $business->owner_id,
                    array_sum($counts), $this->onlyFinished ? ' [ya estaba copiado: solo se completó]' : '',
                    $this->option('dry-run') ? ' [simulación]' : ''));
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
        if ($this->option('finish') && ! $owner->db_name) {
            throw new \RuntimeException('--finish: el dueño aún no tiene BD, no hay nada que completar. Ejecuta gp:consolidate sin --finish.');
        }
        // an old slug like "u3" was named gp_u3 (sqlite: "owner-3.sqlite"), the same as owner #3's database:
        // copying it "into itself" would migrate and duplicate the old data, and --drop-legacy would drop it
        $ownerDriver = $owner->db_driver ?: config('tenancy.driver');
        $ownerDb = $owner->db_name ?: $tenants->databaseNameFor($owner->id, $ownerDriver);
        if ($business->db_driver === $ownerDriver && $business->db_name === $ownerDb) {
            throw new \RuntimeException("La BD vieja {$business->db_name} tiene el mismo nombre que la BD del dueño: renómbrala (y businesses.db_name) antes de pasar el negocio.");
        }
        $createdOwnerDb = $tenants->ensureOwnerDatabase($owner);
        $tenants->migrate($owner);
        $tenants->connect($business, allowLegacy: true);
        $target = DB::connection(TenantManager::CONNECTION);

        // the copy was committed by an earlier run that died before clearing db_name
        $alreadyCopied = $this->hasData($target, $business);
        if ($this->option('finish') || $alreadyCopied) {
            if (! $alreadyCopied) {
                throw new \RuntimeException('--finish: los datos de este negocio no están en la BD del dueño. Ejecuta gp:consolidate sin --finish para copiarlos.');
            }
            if ($mismatches = $this->mismatches($legacy, $target, $business)) {
                throw new \RuntimeException('El negocio ya tiene datos en la BD del dueño pero no coinciden con la BD vieja ('
                    .implode(', ', $mismatches).'); revisa antes de repetir.');
            }
            $this->onlyFinished = true;
            $counts = $this->legacyCounts($legacy);
            if (! $this->option('dry-run')) {
                $this->finish($tenants, $business, $owner, $legacyPath);
            }

            return $counts;
        }

        $counts = [];
        $maps = [];

        $target->beginTransaction();
        try {
            // checked again inside the transaction so a concurrent run cannot slip past it
            if ($this->hasData($target, $business)) {
                throw new \RuntimeException('El negocio ya tiene datos en la BD del dueño; revisa antes de repetir.');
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

            // verified before the commit: a copy that does not match is rolled back, not left half-trusted
            if ($mismatches = $this->mismatches($legacy, $target, $business)) {
                throw new \RuntimeException('La copia no coincide con la BD vieja ('.implode(', ', $mismatches).'); se deshizo y el negocio sigue usando la BD vieja.');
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
            if ($this->option('dry-run') && $createdOwnerDb) {
                $tenants->dropDatabase($owner);
            }
            throw $e;
        }

        $this->finish($tenants, $business, $owner, $legacyPath);

        return $counts;
    }

    /** True when the business already has rows (in any table) in the owner's database. */
    private function hasData($target, Business $business): bool
    {
        foreach ([...TenantManager::TABLES, 'settings'] as $table) {
            if ($target->getSchemaBuilder()->hasTable($table) && $target->table($table)->where('business_id', $business->id)->exists()) {
                return true;
            }
        }

        return false;
    }

    /** @return array<string,int> rows per table in the old database (settings included) */
    private function legacyCounts($legacy): array
    {
        $counts = [];
        foreach ([...TenantManager::TABLES, 'settings'] as $table) {
            if ($legacy->getSchemaBuilder()->hasTable($table)) {
                $counts[$table] = $legacy->table($table)->count();
            }
        }

        return $counts;
    }

    /** @return list<string> "table: old ≠ new" for every table whose row count differs */
    private function mismatches($legacy, $target, Business $business): array
    {
        $out = [];
        foreach ($this->legacyCounts($legacy) as $table => $old) {
            $new = $target->getSchemaBuilder()->hasTable($table)
                ? $target->table($table)->where('business_id', $business->id)->count() : 0;
            if ($old !== $new) {
                $out[] = "{$table}: {$old} ≠ {$new}";
            }
        }

        return $out;
    }

    /** Stops using the old database (already verified) and archives / drops it if asked to. */
    private function finish(TenantManager $tenants, Business $business, $owner, ?string $legacyPath): void
    {
        $old = clone $business; // keeps the old driver and name, to archive / drop it afterwards
        $business->forceFill(['db_driver' => $owner->db_driver, 'db_name' => null])->save();
        DB::purge('legacy');

        if ($this->option('drop-legacy')) {
            $this->dropLegacy($tenants, $old);
        } elseif ($this->option('archive')) {
            if ($legacyPath) {
                $dir = dirname($legacyPath).'/legacy';
                File::ensureDirectoryExists($dir, 0750);
                File::move($legacyPath, $dir.'/'.basename($legacyPath));
                File::delete([$legacyPath.'-wal', $legacyPath.'-shm']);
            } else {
                $this->warn("  --archive solo mueve archivos SQLite: la BD {$old->db_name} ({$old->db_driver}) sigue en el servidor. "
                    .'Bórrala con gp:consolidate --drop-legacy (o a mano) después de comprobar los datos.');
            }
        }
    }

    private function dropLegacy(TenantManager $tenants, Business $old): void
    {
        $name = $old->db_name;
        if (! $this->option('force') && ! $this->confirm("¿Borrar definitivamente la BD vieja {$name} ({$old->db_driver}) de {$old->slug}? Sus datos ya están verificados en la BD del dueño.", false)) {
            $this->warn("  BD vieja {$name} conservada.");

            return;
        }
        try {
            $tenants->dropLegacy($old);
            $this->line("  BD vieja {$name} borrada.");
        } catch (Throwable $e) {
            // the business already uses the owner's database: only the leftover remains
            $this->warn("  No se pudo borrar la BD vieja {$name}: ".$e->getMessage().' (bórrala a mano).');
        }
    }
}
