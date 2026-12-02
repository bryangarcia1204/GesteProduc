<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('settings', function (Blueprint $table) {
            $table->unsignedBigInteger('business_id');
            $table->string('key');
            $table->text('value')->nullable();
            $table->primary(['business_id', 'key']);
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();   // business inside the owner's database
            $table->string('name');
            $table->string('color', 16)->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->timestamps();
        });

        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();   // business inside the owner's database
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('barcode')->nullable();
            $table->decimal('price', 12, 2)->default(0);
            $table->decimal('cost', 12, 2)->default(0);
            $table->decimal('stock', 12, 3)->default(0);
            $table->decimal('min_stock', 12, 3)->default(0);
            $table->boolean('track_stock')->default(true);
            $table->boolean('send_to_kitchen')->default(false);
            $table->boolean('active')->default(true);
            $table->timestamps();
            $table->unique(['business_id', 'barcode']);
        });

        Schema::create('cash_sessions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();   // business inside the owner's database
            $table->unsignedBigInteger('opened_by');   // central user id
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->decimal('opening_amount', 12, 2)->default(0);
            $table->decimal('expected_amount', 12, 2)->nullable();
            $table->decimal('closing_amount', 12, 2)->nullable();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->text('notes')->nullable();
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();   // business inside the owner's database
            $table->foreignId('cash_session_id')->constrained()->cascadeOnDelete();
            $table->string('type');                   // in, out
            $table->decimal('amount', 12, 2);
            $table->string('reason')->nullable();
            $table->timestamps();
        });

        Schema::create('orders', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();   // business inside the owner's database
            $table->string('code')->nullable();
            $table->string('type')->default('counter'); // counter, table, tab, delivery
            $table->string('status')->default('open');  // open, paid, cancelled
            $table->unsignedBigInteger('table_id')->nullable()->index();
            $table->string('tab_name')->nullable();
            $table->unsignedBigInteger('customer_id')->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->foreignId('cash_session_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('discount', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->string('payment_method')->nullable(); // cash, card, transfer, credit
            $table->decimal('amount_received', 12, 2)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();
            $table->index(['status', 'paid_at']);
        });

        Schema::create('order_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();   // business inside the owner's database
            $table->foreignId('order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->decimal('price', 12, 2);
            $table->decimal('quantity', 12, 3)->default(1);
            $table->decimal('total', 12, 2);
            $table->string('notes')->nullable();
            $table->string('kitchen_status')->nullable(); // null (not for kitchen), pending, preparing, ready, served
            $table->timestamps();
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();   // business inside the owner's database
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('type');                    // in, out, adjust, sale, purchase, return
            $table->decimal('quantity', 12, 3);        // signed
            $table->decimal('stock_after', 12, 3);
            $table->string('reason')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['stock_movements', 'order_items', 'orders', 'cash_movements', 'cash_sessions', 'products', 'categories', 'settings'] as $t) {
            Schema::dropIfExists($t);
        }
    }
};
