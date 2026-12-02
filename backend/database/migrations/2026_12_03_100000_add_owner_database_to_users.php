<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One database per OWNER account (not per business): every business of an owner
 * lives inside the owner's database, told apart by a business_id column.
 *
 *  - users.db_driver / users.db_name: the owner's database (null until the owner
 *    creates the first business).
 *  - businesses.db_name becomes legacy: it only holds the old per-business
 *    database until `php artisan gp:consolidate` moves its data into the owner's
 *    database and clears it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('db_driver', 16)->nullable();
            $table->string('db_name')->nullable();
        });

        Schema::table('businesses', function (Blueprint $table) {
            $table->string('db_name')->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['db_driver', 'db_name']);
        });
    }
};
