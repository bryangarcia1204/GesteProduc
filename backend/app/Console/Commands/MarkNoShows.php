<?php

namespace App\Console\Commands;

use App\Models\Business;
use App\Services\TableAvailability;
use App\Services\TenantManager;
use Illuminate\Console\Command;
use Throwable;

/**
 * Marks as "No llegó" (no_show) the pending / confirmed reservations whose party was not seated
 * within the tolerance (TableAvailability::GRACE_AFTER minutes after the time). The same is done
 * lazily whenever reservations or tables are listed; this keeps the reports right even if nobody
 * opens those screens. Runs every five minutes from the scheduler (routes/console.php).
 */
class MarkNoShows extends Command
{
    protected $signature = 'gp:no-shows {slug? : Solo este negocio}';

    protected $description = 'Marca "No llegó" las reservaciones que pasaron la tolerancia sin sentarse';

    public function handle(TenantManager $tenants, TableAvailability $availability): int
    {
        $query = Business::whereNull('db_name')->where('status', 'active');
        if ($slug = $this->argument('slug')) {
            $query->where('slug', $slug);
        }

        $failed = 0;
        foreach ($query->get() as $business) {
            if (! $business->hasModule('reservations') || ! $business->owner?->db_name) {
                continue;
            }
            try {
                $tenants->connect($business);
                $count = $availability->expireNoShows();
                if ($count) {
                    $this->line("✔ {$business->slug}: {$count} reservación(es) marcadas como no llegó");
                }
            } catch (Throwable $e) {
                $failed++;
                $this->error("✘ {$business->slug}: ".$e->getMessage());
            }
        }

        return $failed ? self::FAILURE : self::SUCCESS;
    }
}
