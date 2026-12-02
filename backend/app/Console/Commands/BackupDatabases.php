<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Models\User;
use App\Services\TenantManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * Consistent copy of the central database, of every owner's database and of the
 * old per-business databases that have not been moved yet (gp:consolidate).
 *
 *  - SQLite: VACUUM INTO (safe while the app is running).
 *  - MySQL / PostgreSQL: mysqldump / pg_dump, if installed on the server.
 *
 * Backups go to storage/app/backups/{date}/ (or GP_BACKUP_PATH) and only the
 * last GP_BACKUP_KEEP are kept. Copy that folder off the server as well.
 */
class BackupDatabases extends Command
{
    protected $signature = 'gp:backup {--keep= : Copias a conservar}';

    protected $description = 'Respalda la base de datos central, la de cada dueño y las BD viejas por negocio aún sin pasar';

    public function handle(TenantManager $tenants): int
    {
        $root = rtrim(config('tenancy.backup.path') ?: storage_path('app/backups'), '/');
        $dir = $root.'/'.now()->format('Y-m-d_His');
        File::ensureDirectoryExists($dir.'/tenants', 0750);
        $failed = 0;

        // central
        try {
            $this->dump(config('database.default'), config('database.connections.'.config('database.default')), $dir.'/central');
            $this->line('✔ central');
        } catch (Throwable $e) {
            $failed++;
            $this->error('✘ central: '.$e->getMessage());
        }

        // one database per owner (it holds all of that owner's businesses)
        foreach (User::whereNotNull('db_name')->get() as $owner) {
            try {
                $tenants->connectOwner($owner);
                $this->dump('tenant', config('database.connections.tenant'), $dir.'/tenants/owner-'.$owner->id);
                $this->line("✔ dueño #{$owner->id}");
            } catch (Throwable $e) {
                $failed++;
                $this->error("✘ dueño #{$owner->id}: ".$e->getMessage());
            }
        }

        // old per-business databases still in use (not consolidated yet): their data lives only there
        $legacy = Business::whereNotNull('db_name')->get();
        if ($legacy->isNotEmpty()) {
            File::ensureDirectoryExists($dir.'/legacy', 0750);
        }
        foreach ($legacy as $business) {
            try {
                $tenants->legacyConnection($business);
                $this->dump('legacy', config('database.connections.legacy'), $dir.'/legacy/business-'.$business->id.'-'.$business->slug);
                $this->line("✔ negocio {$business->slug} (BD vieja sin pasar)");
            } catch (Throwable $e) {
                $failed++;
                $this->error("✘ negocio {$business->slug} (BD vieja): ".$e->getMessage());
            } finally {
                DB::purge('legacy');
            }
        }

        $this->rotate($root, (int) ($this->option('keep') ?: config('tenancy.backup.keep', 7)));
        $this->info("Respaldo en {$dir}");

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    private function dump(string $connection, array $config, string $target): void
    {
        switch ($config['driver']) {
            case 'sqlite':
                $file = $target.'.sqlite';
                DB::connection($connection)->statement('VACUUM INTO '.DB::connection($connection)->getPdo()->quote($file));
                @chmod($file, 0640);
                break;

            case 'mysql':
            case 'mariadb':
                $this->exec(['mysqldump', '--single-transaction', '--routines', '-h', $config['host'], '-P', (string) ($config['port'] ?: 3306),
                    '-u', $config['username'], $config['database'], '--result-file='.$target.'.sql'], ['MYSQL_PWD' => (string) $config['password']]);
                break;

            case 'pgsql':
                $this->exec(['pg_dump', '-h', $config['host'], '-p', (string) ($config['port'] ?: 5432), '-U', $config['username'],
                    '-F', 'c', '-f', $target.'.dump', $config['database']], ['PGPASSWORD' => (string) $config['password']]);
                break;

            default:
                throw new \RuntimeException('Motor no soportado: '.$config['driver']);
        }
    }

    private function exec(array $cmd, array $env): void
    {
        $p = new Process($cmd, null, $env, null, 3600);
        $p->run();
        if (! $p->isSuccessful()) {
            throw new \RuntimeException(trim($p->getErrorOutput()) ?: 'falló '.$cmd[0]);
        }
    }

    private function rotate(string $root, int $keep): void
    {
        $dirs = collect(File::directories($root))->sort()->values();
        foreach ($dirs->slice(0, max(0, $dirs->count() - max(1, $keep))) as $old) {
            File::deleteDirectory($old);
        }
    }
}
