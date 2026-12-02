<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which credit orders a customer's abono paid. An abono may target specific orders; otherwise it is
 * applied oldest order first (FIFO). "stage" tells whether the order was still open (por cobrar) or
 * already closed as a credit sale when the abono was applied.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_payment_allocations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();
            $table->unsignedBigInteger('customer_payment_id')->index();
            $table->unsignedBigInteger('customer_id')->index();
            $table->unsignedBigInteger('order_id')->index();
            $table->decimal('amount', 12, 2);
            $table->string('stage');                                // open, paid
            $table->timestamps();
        });

        Schema::table('customer_payments', function (Blueprint $table) {
            $table->unsignedBigInteger('user_id')->nullable();     // who received it
        });
    }

    public function down(): void
    {
        Schema::table('customer_payments', fn (Blueprint $t) => $t->dropColumn('user_id'));
        Schema::dropIfExists('customer_payment_allocations');
    }
};
