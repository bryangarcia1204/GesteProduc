<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Recipes: prepared products are made from ingredients (products flagged is_ingredient,
 * with a unit of measure). A product has one default recipe and optional variations
 * (e.g. oat milk when milk runs out). order_item_ingredients records what each order
 * line consumed so it can be restored, swapped for a variation or written off as merma.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('is_ingredient')->default(false);   // input: not sold on its own
            $table->string('unit', 12)->default('u');           // unit of measure: u, g, kg, ml, l…
        });
        // an input costs fractions of a cent per gram / ml: keep four decimals
        Schema::table('products', fn (Blueprint $t) => $t->decimal('cost', 14, 4)->default(0)->change());
        Schema::table('wastes', fn (Blueprint $t) => $t->decimal('unit_cost', 14, 4)->default(0)->change());

        Schema::create('recipes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();
            $table->unsignedBigInteger('product_id')->index();   // the prepared product
            $table->string('name', 80)->default('Receta base');
            $table->boolean('is_default')->default(false);
            $table->unsignedSmallInteger('prep_minutes')->nullable(); // alerts the preparer when it elapses
            $table->string('notes', 500)->nullable();
            $table->timestamps();
        });

        Schema::create('recipe_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();
            $table->foreignId('recipe_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('ingredient_id');         // product with is_ingredient
            $table->decimal('quantity', 12, 3);                  // per unit made, in the ingredient's unit
            $table->timestamps();
        });

        Schema::create('order_item_ingredients', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('business_id')->index();
            $table->unsignedBigInteger('order_item_id')->index();
            $table->unsignedBigInteger('ingredient_id');
            $table->string('name');
            $table->string('unit', 12)->default('u');
            $table->decimal('quantity', 12, 3);                  // total consumed by the line
            $table->decimal('unit_cost', 14, 4)->default(0);   // inputs cost fractions of a cent per g / ml
            $table->string('status')->default('used');           // used, restored, merma
            $table->timestamps();
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->unsignedBigInteger('recipe_id')->nullable();
            $table->unsignedSmallInteger('prep_minutes')->nullable();
            $table->timestamp('prep_started_at')->nullable();    // when it moved to "preparando"
        });
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $t) => $t->dropColumn(['recipe_id', 'prep_minutes', 'prep_started_at']));
        Schema::dropIfExists('order_item_ingredients');
        Schema::dropIfExists('recipe_items');
        Schema::dropIfExists('recipes');
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn(['is_ingredient', 'unit']));
    }
};
