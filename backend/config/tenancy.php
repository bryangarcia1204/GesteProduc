<?php

return [
    // sqlite | mysql | pgsql — engine used for NEW business databases
    'driver' => env('TENANT_DB_DRIVER', 'sqlite'),

    // Every GesteProduc account that owns businesses gets ONE database; its
    // businesses live inside it (business_id column). Partners only reach the
    // rows of the business they belong to.

    // database name prefix for mysql/pgsql
    'prefix' => env('TENANT_DB_PREFIX', 'gp_'),

    // folder of the SQLite databases (default storage/app/tenants)
    'sqlite_path' => env('TENANT_SQLITE_PATH'),

    // server credentials for mysql/pgsql (needs CREATE / DROP DATABASE privilege).
    // Only used to create and delete business databases.
    'server' => [
        'host' => env('TENANT_DB_HOST', '127.0.0.1'),
        'port' => env('TENANT_DB_PORT'),
        'username' => env('TENANT_DB_USERNAME', 'root'),
        'password' => env('TENANT_DB_PASSWORD', ''),
        // PostgreSQL: database to connect to when creating/dropping others
        'maintenance_db' => env('TENANT_DB_MAINTENANCE', 'postgres'),
        'sslmode' => env('TENANT_DB_SSLMODE', 'prefer'),
    ],

    // Optional day-to-day credentials (recommended in production): a user with
    // privileges only on the business databases ({prefix}*), without CREATE/DROP
    // DATABASE. If empty, the "server" credentials are used.
    'app' => [
        'username' => env('TENANT_DB_APP_USERNAME'),
        'password' => env('TENANT_DB_APP_PASSWORD'),
    ],

    // Maximum businesses a GesteProduc account can create
    'max_per_user' => (int) env('GP_MAX_BUSINESSES_PER_USER', 20),

    // php artisan gp:backup (runs daily from the scheduler)
    'backup' => [
        'enabled' => (bool) env('GP_BACKUP_ENABLED', false),
        'path' => env('GP_BACKUP_PATH'),          // default storage/app/backups
        'keep' => (int) env('GP_BACKUP_KEEP', 7),
    ],
];
