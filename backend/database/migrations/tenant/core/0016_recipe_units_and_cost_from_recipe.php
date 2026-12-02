<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Recipes and product costs:
 *  - recipe_items.unit: a recipe line keeps its own unit (200 g of an ingredient counted in kg) and is
 *    converted to the ingredient's unit when consumed or costed. Existing lines were written in the
 *    ingredient's unit, so they take it.
 *  - products.cost_from_recipe: the product's cost follows the cost of its default recipe (kept in sync
 *    when the recipe or the cost of its ingredients changes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('recipe_items', function (Blueprint $table) {
            $table->string('unit', 12)->nullable();
        });
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('cost_from_recipe')->default(false);
        });

        foreach (DB::table('products')->where('is_ingredient', true)->get(['id', 'unit']) as $ingredient) {
            DB::table('recipe_items')->where('ingredient_id', $ingredient->id)->whereNull('unit')
                ->update(['unit' => $ingredient->unit ?: 'u']);
        }
    }

    public function down(): void
    {
        Schema::table('products', fn (Blueprint $t) => $t->dropColumn('cost_from_recipe'));
        Schema::table('recipe_items', fn (Blueprint $t) => $t->dropColumn('unit'));
    }
};
