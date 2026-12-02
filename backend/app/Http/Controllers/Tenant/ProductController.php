<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Product;
use App\Models\Tenant\StockMovement;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductController extends TenantController
{
    public function index(Request $request)
    {
        $q = Product::with('category:id,name,color')->orderBy('name');

        if ($request->boolean('active_only')) {
            $q->where('active', true);
        }
        if ($request->filled('category_id')) {
            $q->where('category_id', $request->integer('category_id'));
        }
        if ($request->filled('search')) {
            $s = '%'.$request->string('search').'%';
            $q->where(fn ($w) => $w->where('name', 'like', $s)->orWhere('barcode', 'like', $s));
        }
        if ($request->boolean('low_stock')) {
            $q->where('track_stock', true)->whereColumn('stock', '<=', 'min_stock');
        }

        return $q->get();
    }

    public function barcode($business, string $code)
    {
        return Product::where('barcode', $code)->where('active', true)->firstOrFail();
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $initial = (float) ($data['stock'] ?? 0);
        $product = Product::create($data);

        if ($product->track_stock && $initial != 0) {
            StockMovement::create([
                'product_id' => $product->id, 'type' => 'in', 'quantity' => $initial,
                'stock_after' => $initial, 'reason' => 'Stock inicial', 'user_id' => $request->user()->id,
            ]);
        }

        return response()->json($product->load('category'), 201);
    }

    public function update(Request $request, $business, int $id)
    {
        $product = Product::findOrFail($id);
        $data = $this->validated($request, $product->id);
        unset($data['stock']); // stock changes only through movements
        $product->update($data);

        return $product->load('category');
    }

    public function destroy($business, int $id)
    {
        Product::findOrFail($id)->delete();

        return response()->noContent();
    }

    /** Manual inventory movement: in, out, adjust (set absolute value). */
    public function adjustStock(Request $request, $business, int $id)
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(['in', 'out', 'adjust'])],
            'quantity' => 'required|numeric|min:0',
            'reason' => 'nullable|string|max:190',
        ]);

        return $this->tenantDb()->transaction(function () use ($data, $id, $request) {
            $product = Product::lockForUpdate()->findOrFail($id);
            $delta = match ($data['type']) {
                'in' => (float) $data['quantity'],
                'out' => -(float) $data['quantity'],
                'adjust' => (float) $data['quantity'] - $product->stock,
            };
            $product->stock = $product->stock + $delta;
            $product->save();

            StockMovement::create([
                'product_id' => $product->id, 'type' => $data['type'], 'quantity' => $delta,
                'stock_after' => $product->stock, 'reason' => $data['reason'] ?? null,
                'user_id' => $request->user()->id,
            ]);

            return $product->load('category');
        });
    }

    public function movements(Request $request)
    {
        $q = StockMovement::with('product:id,name')->latest()->limit(200);
        if ($request->filled('product_id')) {
            $q->where('product_id', $request->integer('product_id'));
        }

        return $q->get();
    }

    private function validated(Request $request, ?int $ignoreId = null): array
    {
        return $request->validate([
            'name' => 'required|string|max:120',
            'category_id' => ['nullable', 'integer', $this->exists('categories')],
            'barcode' => ['nullable', 'string', 'max:64', Rule::unique('tenant.products', 'barcode')->where('business_id', app(\App\Services\TenantManager::class)->currentId())->ignore($ignoreId)],
            'price' => 'required|numeric|min:0',
            'cost' => 'nullable|numeric|min:0',
            'stock' => 'nullable|numeric',
            'min_stock' => 'nullable|numeric|min:0',
            'track_stock' => 'boolean',
            'send_to_kitchen' => 'boolean',
            'active' => 'boolean',
            'description' => 'nullable|string|max:1000',
            'image_url' => ['nullable', 'string', 'max:500', 'regex:#^https?://#i'],
        ], ['image_url.regex' => 'La imagen debe ser una URL que empiece por https://']);
    }
}
