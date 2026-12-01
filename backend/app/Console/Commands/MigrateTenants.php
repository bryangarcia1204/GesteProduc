<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Services\TenantManager;
use Illuminate\Console\Command;
use Throwable;

/**
 * Runs pending migrations on every business database (core + its modules).
 * Needed when a new version adds tables or columns, e.g. the public page fields.
 */
class MigrateTenants extends Command
{
    protected $signature = 'tenants:migrate {slug? : Solo este negocio}';

    protected $description = 'Aplica las migraciones pendientes en la base de datos de cada negocio';

    public function handle(TenantManager $tenants): int
    {
        $query = Business::where('status', 'active');
        if ($slug = $this->argument('slug')) {
            $query->where('slug', $slug);
        }

        $failed = 0;
        foreach ($query->get() as $business) {
            try {
                $tenants->migrate($business);
                $this->line("✔ {$business->slug}");
            } catch (Throwable $e) {
                $failed++;
                $this->error("✘ {$business->slug}: ".$e->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
