<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Card / transfer payments of the workers' debts:
 *  - an optional proof (image or PDF) kept on a private disk, namespaced by business;
 *  - owner/admin confirmation: a payment registered by someone who is not owner/admin stays
 *    "pending" (it does not reduce the debt) until an owner/admin confirms or rejects it.
 * Existing payments were already counted in the debt: they are "confirmed".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debt_payments', function (Blueprint $table) {
            $table->string('status')->default('confirmed');       // confirmed, pending, rejected
            $table->string('proof_path')->nullable();              // private disk path (debt-proofs/business-{id}/…)
            $table->string('proof_name', 190)->nullable();         // original file name
            $table->string('proof_mime', 100)->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable(); // owner/admin who confirmed / rejected it
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note', 500)->nullable();        // reason of a rejection
        });
    }

    public function down(): void
    {
        Schema::table('debt_payments', fn (Blueprint $t) => $t->dropColumn([
            'status', 'proof_path', 'proof_name', 'proof_mime', 'reviewed_by', 'reviewed_at', 'review_note',
        ]));
    }
};
