<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\TenantManager;
use Illuminate\Console\Command;
use Throwable;

/**
 * Runs pending migrations on the database of every owner (core + the modules of
 * all the owner's businesses). Needed when a new version adds tables or columns.
 */
class MigrateTenants extends Command
{
    protected $signature = 'tenants:migrate {owner? : Solo la BD de este dueño (id de usuario)}';

    protected $description = 'Aplica las migraciones pendientes en la base de datos de cada dueño';

    public function handle(TenantManager $tenants): int
    {
        $query = User::whereNotNull('db_name');
        if ($id = $this->argument('owner')) {
            $query->where('id', $id);
        }

        $failed = 0;
        foreach ($query->get() as $owner) {
            try {
                $tenants->migrate($owner);
                $this->line("✔ dueño #{$owner->id}");
            } catch (Throwable $e) {
                $failed++;
                $this->error("✘ dueño #{$owner->id}: ".$e->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
