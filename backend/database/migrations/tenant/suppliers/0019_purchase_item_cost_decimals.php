<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * purchase_items.cost with 6 decimals, the same as products.cost (core/0018): an input bought by the
 * gram costs fractions of a cent, and a purchase with "actualizar costo" copies it into the product.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_items', fn (Blueprint $t) => $t->decimal('cost', 16, 6)->change());
    }

    public function down(): void
    {
        Schema::table('purchase_items', fn (Blueprint $t) => $t->decimal('cost', 12, 2)->change());
    }
};
