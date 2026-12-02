<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cash register:
 *  - who registered each cash movement (entrada / salida de efectivo);
 *  - the reconciliation snapshot of a shift close (conteo vs esperado, órdenes, faltantes, deudas),
 *    so past closes can be reviewed later.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('cash_movements', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable();    // central user id of who registered it
        });

        Schema::table('cash_sessions', function (Blueprint $table) {
            // JSON snapshot taken when the shift closed. longText: with a big catalog the reconciliation
            // easily passes the 64 KB of a MySQL TEXT and the close would fail
            $table->longText('close_report')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('cash_sessions', fn (Blueprint $t) => $t->dropColumn('close_report'));
        Schema::table('cash_movements', fn (Blueprint $t) => $t->dropColumn('user_id'));
    }
};
