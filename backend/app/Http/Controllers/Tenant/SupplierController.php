<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Product;
use App\Models\Tenant\Purchase;
use App\Models\Tenant\StockMovement;
use App\Models\Tenant\Supplier;
use App\Services\RecipeCosting;
use Illuminate\Http\Request;

/** Suppliers and purchases (restock inventory). */
class SupplierController extends TenantController
{
    public function index()
    {
        return Supplier::withCount('purchases')->orderBy('name')->get();
    }

    public function store(Request $request)
    {
        return response()->json(Supplier::create($this->validated($request)), 201);
    }

    public function update(Request $request, $business, int $id)
    {
        $s = Supplier::findOrFail($id);
        $s->update($this->validated($request));

        return $s;
    }

    public function destroy($business, int $id)
    {
        Supplier::findOrFail($id)->delete();

        return response()->noContent();
    }

    public function purchases()
    {
        return Purchase::with('supplier:id,name', 'items.product:id,name')->latest()->limit(100)->get();
    }

    public function storePurchase(Request $request)
    {
        $data = $request->validate([
            'supplier_id' => ['nullable', 'integer', $this->exists('suppliers')],
            'reference' => 'nullable|string|max:80',
            'update_cost' => 'boolean',
            'items' => 'required|array|min:1',
            'items.*.product_id' => ['required', 'integer', $this->exists('products')],
            'items.*.quantity' => 'required|numeric|gt:0',
            'items.*.cost' => 'required|numeric|min:0',
        ]);

        $purchase = $this->tenantDb()->transaction(function () use ($data, $request) {
            $purchase = Purchase::create([
                'supplier_id' => $data['supplier_id'] ?? null,
                'reference' => $data['reference'] ?? null,
                'user_id' => $request->user()->id,
            ]);
            $total = 0;

            foreach ($data['items'] as $row) {
                // unit cost with 6 decimals (an input bought by the gram costs fractions of a cent)
                $row['cost'] = round((float) $row['cost'], 6);
                $lineTotal = round($row['quantity'] * $row['cost'], 2);
                $total += $lineTotal;
                $purchase->items()->create($row + ['total' => $lineTotal]);

                $product = Product::lockForUpdate()->find($row['product_id']);
                $product->stock = $product->stock + $row['quantity'];
                if ($data['update_cost'] ?? true) {
                    $product->cost = $row['cost'];
                }
                $costChanged = $product->isDirty('cost');
                $product->save();
                if ($costChanged && $product->is_ingredient) {
                    app(RecipeCosting::class)->syncForIngredient($product->id); // products whose cost follows their recipe
                }

                StockMovement::create([
                    'product_id' => $product->id, 'type' => 'purchase', 'quantity' => $row['quantity'],
                    'stock_after' => $product->stock,
                    'reason' => 'Compra #'.$purchase->id.($purchase->reference ? ' ('.$purchase->reference.')' : ''),
                    'user_id' => $request->user()->id,
                ]);
            }

            $purchase->update(['total' => $total]);

            return $purchase;
        });

        return response()->json($purchase->load('supplier:id,name', 'items.product:id,name'), 201);
    }

    private function validated(Request $request): array
    {
        return $request->validate([
            'name' => 'required|string|max:120',
            'contact' => 'nullable|string|max:120',
            'phone' => 'nullable|string|max:40',
            'email' => 'nullable|email|max:190',
        ]);
    }
}
