<?php

namespace App\Services;

use App\Models\Tenant\Product;
use App\Models\Tenant\Recipe;
use App\Models\Tenant\RecipeItem;

/**
 * Cost of the recipes (what one unit of a prepared product costs to make) and the link between
 * that cost and products.cost: a product with cost_from_recipe keeps the cost of its default
 * recipe, recalculated whenever the recipe or the cost of one of its ingredients changes.
 */
class RecipeCosting
{
    /** Cost of one recipe line, converting its quantity to the ingredient's unit. */
    public function lineCost(RecipeItem $line): float
    {
        $ingredient = $line->ingredient;
        if (! $ingredient) {
            return 0.0;
        }

        return $line->quantityIn($ingredient->unit) * (float) $ingredient->cost;
    }

    /** What one unit made with this recipe costs (6 decimals: inputs cost fractions of a cent). */
    public function cost(Recipe $recipe): float
    {
        $recipe->loadMissing('items.ingredient');

        return round($recipe->items->sum(fn (RecipeItem $line) => $this->lineCost($line)), 6);
    }

    /** Estimated cost of each product's default recipe, keyed by product id. */
    public function defaultCosts(): array
    {
        return Recipe::with('items.ingredient')->where('is_default', true)->get()
            ->filter(fn (Recipe $r) => $r->items->isNotEmpty())
            ->mapWithKeys(fn (Recipe $r) => [$r->product_id => $this->cost($r)])->all();
    }

    /** Copies the default recipe's cost into the product when it follows its recipe. */
    public function syncProduct(int $productId): void
    {
        $product = Product::find($productId);
        if (! $product || ! $product->cost_from_recipe) {
            return;
        }
        $recipe = Recipe::where('product_id', $productId)->where('is_default', true)->first();
        if (! $recipe) {
            // no recipe left to follow: its cost goes back to being typed by hand (it keeps the last value)
            $product->forceFill(['cost_from_recipe' => false])->save();

            return;
        }
        $cost = $this->cost($recipe);
        if (abs($cost - (float) $product->cost) > 0.0000001) {
            $product->forceFill(['cost' => $cost])->save();
        }
    }

    /** An ingredient changed its cost (or unit): every product that follows a recipe using it is updated. */
    public function syncForIngredient(int $ingredientId): void
    {
        $productIds = Recipe::where('is_default', true)
            ->whereIn('id', RecipeItem::where('ingredient_id', $ingredientId)->select('recipe_id'))
            ->pluck('product_id')->unique();

        Product::whereIn('id', $productIds)->where('cost_from_recipe', true)->pluck('id')
            ->each(fn ($id) => $this->syncProduct((int) $id));
    }
}
