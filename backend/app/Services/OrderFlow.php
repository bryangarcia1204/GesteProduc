<?php

namespace App\Services;

use App\Models\Tenant\ItemIngredient;
use App\Models\Tenant\Order;
use App\Models\Tenant\OrderItem;
use App\Models\Tenant\Product;
use App\Models\Tenant\Recipe;
use App\Models\Tenant\StockMovement;
use App\Models\Tenant\Waste;
use App\Models\User;

/**
 * "Marchar": the order is closed to new notes and handed to the preparer (or the
 * product is taken to the customer). From that moment the product is gone from the
 * shelf, so the inventory is deducted here, not when the order is paid.
 *
 * A prepared product with a recipe consumes its INGREDIENTS instead (what each line
 * consumed is kept in order_item_ingredients so it can be restored, swapped for a
 * recipe variation or written off as merma).
 */
class OrderFlow
{
    /** Marcha every item not yet fired. Returns how many items were fired. */
    public function fire(Order $order, User $user, bool $toKitchen = true): int
    {
        $items = $order->items()->whereNull('fired_at')->get();
        $value = (float) $items->sum('total');

        foreach ($items as $item) {
            $item->fired_at = now();
            if ($toKitchen && $item->kitchen_status === 'draft') {
                $item->kitchen_status = 'pending'; // shows up on the kitchen / bar screen
            }
            $this->deduct($item, $order, $user, 'Marcha');
            $item->save();
        }

        if ($items->isNotEmpty() && ! $order->fired_at) {
            $order->forceFill(['fired_at' => now()])->save();
        }

        // the customer of the order now has the products: what was marchado is their debt (credit limit applies)
        if ($items->isNotEmpty() && ($business = app(TenantManager::class)->current())) {
            app(CreditService::class)->onFire($business, $order, $value);
        }

        return $items->count();
    }

    /** Takes the item out of the inventory once (idempotent). */
    public function deduct(OrderItem $item, Order $order, User $user, string $label, ?Recipe $recipeOverride = null): void
    {
        if ($item->stock_deducted) {
            return;
        }

        if ($item->product_id) {
            $product = Product::lockForUpdate()->find($item->product_id);
            if ($product) {
                $recipe = $recipeOverride ?? $this->defaultRecipe($product);
                if ($recipe) {
                    $this->consume($item, $order, $user, $recipe, $product);
                }
                if ($product->track_stock) {
                    $product->stock = $product->stock - $item->quantity;
                    $product->save();
                    StockMovement::create([
                        'product_id' => $product->id, 'type' => 'sale', 'quantity' => -$item->quantity,
                        'stock_after' => $product->stock, 'reason' => $label.' #'.$order->code,
                        'user_id' => $user->id,
                    ]);
                }
            }
        }

        $item->stock_deducted = true;
    }

    public function defaultRecipe(Product $product): ?Recipe
    {
        $recipe = Recipe::where('product_id', $product->id)->where('is_default', true)->with('items')->first();

        return $recipe && $recipe->items->isNotEmpty() ? $recipe : null;
    }

    /** Takes the recipe's ingredients out of the inventory for this line. */
    public function consume(OrderItem $item, Order $order, User $user, Recipe $recipe, Product $product): void
    {
        $recipe->loadMissing('items');
        foreach ($recipe->items as $line) {
            $ingredient = Product::lockForUpdate()->find($line->ingredient_id);
            if (! $ingredient) {
                continue;
            }
            $qty = round($line->quantity * $item->quantity, 3);
            $ingredient->stock = $ingredient->stock - $qty;
            $ingredient->save();
            StockMovement::create([
                'product_id' => $ingredient->id, 'type' => 'production', 'quantity' => -$qty,
                'stock_after' => $ingredient->stock,
                'reason' => "Elaboración #{$order->code}: ".(float) $item->quantity.' × '.$product->name.($recipe->is_default ? '' : " ({$recipe->name})"),
                'user_id' => $user->id,
            ]);
            ItemIngredient::create([
                'order_item_id' => $item->id, 'ingredient_id' => $ingredient->id, 'name' => $ingredient->name,
                'unit' => $ingredient->unit, 'quantity' => $qty, 'unit_cost' => $ingredient->cost, 'status' => 'used',
            ]);
        }

        // a variation without its own time inherits the base recipe's
        $item->recipe_id = $recipe->id;
        $item->prep_minutes = $recipe->prep_minutes
            ?? Recipe::where('product_id', $product->id)->where('is_default', true)->value('prep_minutes');
    }

    /** Gives back to the inventory what the line consumed (ingredients and, optionally, the product's own stock). */
    public function restore(OrderItem $item, User $user, string $reason, bool $includeProduct = true): void
    {
        foreach (ItemIngredient::where('order_item_id', $item->id)->where('status', 'used')->get() as $row) {
            $ingredient = Product::lockForUpdate()->find($row->ingredient_id);
            if ($ingredient) {
                $ingredient->stock = $ingredient->stock + $row->quantity;
                $ingredient->save();
                StockMovement::create([
                    'product_id' => $ingredient->id, 'type' => 'return', 'quantity' => $row->quantity,
                    'stock_after' => $ingredient->stock, 'reason' => $reason, 'user_id' => $user->id,
                ]);
            }
            $row->update(['status' => 'restored']);
        }

        if ($includeProduct && $item->stock_deducted && $item->product_id) {
            $product = Product::lockForUpdate()->find($item->product_id);
            if ($product && $product->track_stock) {
                $product->stock = $product->stock + $item->quantity;
                $product->save();
                StockMovement::create([
                    'product_id' => $product->id, 'type' => 'return', 'quantity' => $item->quantity,
                    'stock_after' => $product->stock, 'reason' => $reason, 'user_id' => $user->id,
                ]);
            }
            $item->stock_deducted = false;
        }
    }

    /** The preparer changes the recipe of a line (a variation) before it is ready: swaps the consumption. */
    public function swapRecipe(OrderItem $item, Order $order, Recipe $recipe, User $user): void
    {
        $product = Product::lockForUpdate()->findOrFail($item->product_id);

        if (! $item->stock_deducted) {
            // legacy line that never left the inventory: its first (and only) deduction uses the chosen recipe
            $this->deduct($item, $order, $user, 'Marcha', $recipe);
        } else {
            $this->restore($item, $user, 'Cambio de variación: '.$recipe->name, includeProduct: false);
            $this->consume($item, $order, $user, $recipe, $product);
        }
        $item->save();
    }

    /**
     * Ingredients (or, with no recipe, the product itself) already used for a line that is
     * lost after preparation started: written off as merma. The stock already left at marcha,
     * so nothing is adjusted again and nobody is charged.
     */
    public function writeOff(OrderItem $item, Order $order, int $userId, string $reason): void
    {
        $note = mb_substr("Orden #{$order->code}: {$item->name} — {$reason}", 0, 190);
        $rows = ItemIngredient::where('order_item_id', $item->id)->where('status', 'used')->get();

        if ($rows->isEmpty()) {
            $cost = (float) ($item->product_id ? Product::whereKey($item->product_id)->value('cost') : 0);
            Waste::create([
                'product_id' => $item->product_id, 'name' => $item->name, 'quantity' => $item->quantity,
                'unit_cost' => $cost, 'total_cost' => round($cost * $item->quantity, 2),
                'reason' => 'cancelled_order', 'source' => 'prep', 'order_id' => $order->id,
                'stock_adjusted' => false, 'notes' => $note, 'user_id' => $userId,
            ]);

            return;
        }

        foreach ($rows as $row) {
            Waste::create([
                'product_id' => $row->ingredient_id, 'name' => $row->name, 'quantity' => $row->quantity,
                'unit_cost' => $row->unit_cost, 'total_cost' => round($row->unit_cost * $row->quantity, 2),
                'reason' => 'cancelled_order', 'source' => 'prep', 'order_id' => $order->id,
                'stock_adjusted' => false, 'notes' => $note, 'user_id' => $userId,
            ]);
            $row->update(['status' => 'merma']);
        }
    }
}
