<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Audit trail of orders:
 *  - orders.updated_by: last user who edited the order (notes, customer, table, discount…);
 *  - order_events: who did what to an order and its lines (edits after marchar, kitchen states,
 *    recipe variations, cancellations, payment), so an owner/admin can review it later and
 *    spot suspicious patterns (a line moved to "preparando" and cancelled right after).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->unsignedBigInteger('updated_by')->nullable();  // central user id
        });

        Schema::create('order_events', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('order_item_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable();     // central user id of who did it
            $table->string('type', 40);                            // edit, fired, kitchen_status, variation, item_cancelled, cancelled, paid
            $table->string('from')->nullable();
            $table->string('to')->nullable();
            $table->text('data')->nullable();                      // JSON with the details
            $table->string('reason', 190)->nullable();
            $table->timestamp('created_at')->nullable();
            $table->index(['business_id', 'order_id']);
            $table->index(['business_id', 'type', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_events');
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn('updated_by'));
    }
};
