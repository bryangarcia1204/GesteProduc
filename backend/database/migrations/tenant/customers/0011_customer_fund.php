<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Customer "fondo": money the customer left in advance (saldo a favor / prepago) that an owner/admin
 * assigns. Purchases consume it before they turn into debt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->decimal('fund', 12, 2)->default(0);
        });

        Schema::create('customer_fund_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();
            $table->unsignedBigInteger('customer_id')->index();
            $table->string('type');                                // deposit, withdraw, use, release
            $table->decimal('amount', 12, 2);
            $table->string('method')->nullable();                  // cash, card, transfer (deposit / withdraw)
            $table->unsignedBigInteger('order_id')->nullable();    // use / release
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('notes', 190)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_fund_movements');
        Schema::table('customers', fn (Blueprint $t) => $t->dropColumn('fund'));
    }
};
