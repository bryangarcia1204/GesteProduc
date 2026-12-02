<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// ---- GesteProduc: tareas programadas (cron: * * * * * php artisan schedule:run) ----
use Illuminate\Support\Facades\Schedule;

Schedule::command('sanctum:prune-expired --hours=24')->daily();
// Only useful with SQLite on a persistent volume; managed databases (Railway
// PostgreSQL) have their own backups.
if (config('tenancy.backup.enabled')) {
    Schedule::command('gp:backup')->dailyAt('03:30')->withoutOverlapping();
}

// Reservations not seated within the tolerance become "No llegó" (also done lazily when listing).
Schedule::command('gp:no-shows')->everyFiveMinutes()->withoutOverlapping();
