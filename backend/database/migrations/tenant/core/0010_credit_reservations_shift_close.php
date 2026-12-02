<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * - orders.on_credit / credit_amount: a marchada order of a registered customer is debt of the customer
 *   (visible in Clientes / Crédito) until it is paid.
 * - orders.reservation_id: the reservation the table order is seating.
 * - staff_debts.due_at: deadline ("plazo") to return a missing product materially.
 * - shift_findings: things found when a shift is closed that an owner/admin must decide on
 *   (an order left without marchar: the worker explains, the admin decides whether to charge it).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->boolean('on_credit')->default(false);
            $table->decimal('credit_amount', 12, 2)->default(0);
            $table->unsignedBigInteger('reservation_id')->nullable()->index();
        });

        Schema::table('staff_debts', function (Blueprint $table) {
            $table->timestamp('due_at')->nullable();
        });

        Schema::create('shift_findings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();
            $table->unsignedBigInteger('cash_session_id')->index();
            $table->string('kind')->default('unfired_order');
            $table->unsignedBigInteger('user_id');                 // worker who answers for it
            $table->unsignedBigInteger('order_id')->nullable();
            $table->decimal('amount', 12, 2)->default(0);          // value that would be charged
            $table->text('explanation');                           // why the worker says it happened
            $table->text('details')->nullable();                   // JSON: order code, items
            $table->string('status')->default('pending');          // pending, debt_applied, dismissed
            $table->unsignedBigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->unsignedBigInteger('debt_id')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shift_findings');
        Schema::table('staff_debts', fn (Blueprint $t) => $t->dropColumn('due_at'));
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['on_credit', 'credit_amount', 'reservation_id']));
    }
};
