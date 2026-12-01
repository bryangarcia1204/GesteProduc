<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Production hardening:
 *  - Custom domains must be verified (DNS TXT record) before they are served.
 *    The unique index moves to the application: several businesses may *claim*
 *    a domain, but only the one that proves ownership gets it. That way nobody
 *    can block a domain that is not theirs.
 *  - SQLite business databases are stored relative to storage/app/tenants, so
 *    the project can be moved to another folder or server.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropUnique(['custom_domain']);
        });
        Schema::table('businesses', function (Blueprint $table) {
            $table->index('custom_domain');
            $table->string('custom_domain_token', 64)->nullable();
            $table->timestamp('custom_domain_verified_at')->nullable();
        });

        foreach (DB::table('businesses')->where('db_driver', 'sqlite')->get(['id', 'db_name']) as $b) {
            if (str_contains($b->db_name, '/') || str_contains($b->db_name, '\\')) {
                DB::table('businesses')->where('id', $b->id)->update(['db_name' => basename($b->db_name)]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropIndex(['custom_domain']);
            $table->dropColumn(['custom_domain_token', 'custom_domain_verified_at']);
        });
        Schema::table('businesses', function (Blueprint $table) {
            $table->unique('custom_domain');
        });
    }
};
