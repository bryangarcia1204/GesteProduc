<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marcha (order sent to the preparer / handed to the customer), merma (waste) and
 * worker debts (cancelled-after-marcha orders, cash and stock shortages).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->timestamp('fired_at')->nullable();            // "marchado"
            $table->boolean('stock_deducted')->default(false);    // inventory already taken out
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->timestamp('fired_at')->nullable();            // first marcha of the order
            $table->timestamp('cancelled_at')->nullable();
            $table->unsignedBigInteger('cancelled_by')->nullable();
            $table->string('cancel_reason', 190)->nullable();
        });

        Schema::table('cash_sessions', function (Blueprint $table) {
            $table->unsignedBigInteger('responsible_user_id')->nullable(); // answers for the shift's shortage
        });

        Schema::create('wastes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');                               // product name when it happened
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_cost', 12, 2)->default(0);
            $table->decimal('total_cost', 12, 2)->default(0);
            $table->string('reason')->default('other');           // breakage, expired, spoiled, prep_error, cancelled_order, other
            $table->string('source')->default('manual');          // manual, cancelled_order, prep
            $table->unsignedBigInteger('order_id')->nullable()->index();
            $table->boolean('stock_adjusted')->default(true);     // false: the stock was already taken out earlier
            $table->string('notes', 190)->nullable();
            $table->unsignedBigInteger('user_id')->nullable();    // who registered it
            $table->timestamps();
        });

        Schema::create('staff_debts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();
            $table->unsignedBigInteger('user_id');                // central user id of the responsible worker
            $table->string('kind');                               // cancelled_order, cash_shortage, stock_shortage
            $table->string('concept', 190);
            $table->decimal('amount', 12, 2);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->string('status')->default('open');            // open, recovery_reported, paid, returned
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('cash_session_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->decimal('quantity', 12, 3)->nullable();
            $table->text('details')->nullable();                  // JSON: items, expected/counted…
            $table->text('recovery_note')->nullable();
            $table->timestamp('recovery_reported_at')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('resolved_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->text('resolution_note')->nullable();
            $table->timestamps();
            $table->index(['business_id', 'user_id', 'status']);
        });

        Schema::create('debt_payments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();
            $table->foreignId('debt_id')->constrained('staff_debts')->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->string('method')->default('cash');            // cash, card, transfer
            $table->unsignedBigInteger('cash_movement_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();    // who received the money
            $table->string('notes', 190)->nullable();
            $table->timestamps();
        });

        // Existing data was written with the old rule (inventory taken out when paid)
        DB::table('order_items')
            ->whereIn('order_id', DB::table('orders')->where('status', 'paid')->select('id'))
            ->update(['fired_at' => DB::raw('created_at'), 'stock_deducted' => true]);
        DB::table('order_items')
            ->whereNull('fired_at')
            ->whereIn('kitchen_status', ['pending', 'preparing', 'ready', 'served'])
            ->whereIn('order_id', DB::table('orders')->where('status', 'open')->select('id'))
            ->update(['fired_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::dropIfExists('debt_payments');
        Schema::dropIfExists('staff_debts');
        Schema::dropIfExists('wastes');
        Schema::table('cash_sessions', fn (Blueprint $t) => $t->dropColumn('responsible_user_id'));
        Schema::table('orders', fn (Blueprint $t) => $t->dropColumn(['fired_at', 'cancelled_at', 'cancelled_by', 'cancel_reason']));
        Schema::table('order_items', fn (Blueprint $t) => $t->dropColumn(['fired_at', 'stock_deducted']));
    }
};
