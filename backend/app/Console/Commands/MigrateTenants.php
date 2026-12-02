<?php

namespace App\Console\Commands;

use App\Models\Business;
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
    protected $signature = 'tenants:migrate {owner? : Solo la BD de este dueño: su id de usuario o el slug de uno de sus negocios}';

    protected $description = 'Aplica las migraciones pendientes en la base de datos de cada dueño';

    public function handle(TenantManager $tenants): int
    {
        $query = User::whereNotNull('db_name');
        $arg = $this->argument('owner');
        if ($arg !== null && $arg !== '') {
            $owner = $this->resolveOwner((string) $arg);
            if (! $owner) {
                $this->error("No existe un dueño con id \"{$arg}\" ni un negocio con ese slug.");

                return self::FAILURE;
            }
            if (! $owner->db_name) {
                $this->error("El dueño #{$owner->id} todavía no tiene base de datos (no ha creado negocios o están pendientes de gp:consolidate).");

                return self::FAILURE;
            }
            $query->whereKey($owner->id);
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

    /** A numeric argument is the owner's user id (or, failing that, a slug); anything else is the slug of one of the owner's businesses. */
    private function resolveOwner(string $arg): ?User
    {
        $byId = ctype_digit($arg) ? User::find((int) $arg) : null;

        return $byId ?? Business::where('slug', $arg)->first()?->owner;
    }
}
