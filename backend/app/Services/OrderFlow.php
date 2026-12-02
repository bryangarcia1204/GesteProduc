<?php

namespace App\Services;

use App\Models\Tenant\Order;
use App\Models\Tenant\OrderItem;
use App\Models\Tenant\Product;
use App\Models\Tenant\StockMovement;
use App\Models\User;

/**
 * "Marchar": the order is closed to new notes and handed to the preparer (or the
 * product is taken to the customer). From that moment the product is gone from the
 * shelf, so the inventory is deducted here, not when the order is paid.
 */
class OrderFlow
{
    /** Marcha every item not yet fired. Returns how many items were fired. */
    public function fire(Order $order, User $user, bool $toKitchen = true): int
    {
        $items = $order->items()->whereNull('fired_at')->get();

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

        return $items->count();
    }

    /** Takes the item out of the inventory once (idempotent). */
    public function deduct(OrderItem $item, Order $order, User $user, string $label): void
    {
        if ($item->stock_deducted) {
            return;
        }

        if ($item->product_id) {
            $product = Product::lockForUpdate()->find($item->product_id);
            if ($product && $product->track_stock) {
                $product->stock = $product->stock - $item->quantity;
                $product->save();
                StockMovement::create([
                    'product_id' => $product->id, 'type' => 'sale', 'quantity' => -$item->quantity,
                    'stock_after' => $product->stock, 'reason' => $label.' #'.$order->code,
                    'user_id' => $user->id,
                ]);
            }
        }

        $item->stock_deducted = true;
    }
}
