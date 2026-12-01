<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * - businesses.port / custom_domain: each business gets its own address
 *   ({slug}.{PORTAL_DOMAIN}, a dedicated local port, or a domain of its own).
 * - users.business_id / username: staff accounts that belong to ONE business
 *   and can only sign in through that business' address.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('businesses', function (Blueprint $table) {
            $table->unsignedInteger('port')->nullable()->unique();
            $table->string('custom_domain')->nullable()->unique();
        });

        $port = (int) config('portal.port_start', 5201);
        foreach (DB::table('businesses')->orderBy('id')->pluck('id') as $id) {
            DB::table('businesses')->where('id', $id)->update(['port' => $port++]);
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
            $table->foreignId('business_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('username', 60)->nullable();
            $table->unique(['business_id', 'username']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['business_id', 'username']);
            $table->dropConstrainedForeignId('business_id');
            $table->dropColumn('username');
        });
        Schema::table('businesses', function (Blueprint $table) {
            $table->dropColumn(['port', 'custom_domain']);
        });
    }
};
