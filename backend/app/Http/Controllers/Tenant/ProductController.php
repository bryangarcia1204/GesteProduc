<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Product;
use App\Models\Tenant\StockMovement;
use App\Models\Tenant\Waste;
use App\Services\StaffDebts;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductController extends TenantController
{
    public function __construct(private StaffDebts $debts) {}

    public function index(Request $request)
    {
        $q = Product::with('category:id,name,color')->orderBy('name');

        if ($request->boolean('active_only')) {
            $q->where('active', true)->where('is_ingredient', false); // what can be sold
        }
        if ($request->filled('kind')) {
            $q->where('is_ingredient', $request->input('kind') === 'ingredient');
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
        return Product::where('barcode', $code)->where('active', true)->where('is_ingredient', false)->firstOrFail();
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
        $this->assertIngredientFlag($product, $data);
        $product->update($data);

        return $product->load('category');
    }

    public function destroy($business, int $id)
    {
        $product = Product::findOrFail($id);
        abort_if(\App\Models\Tenant\RecipeItem::where('ingredient_id', $product->id)->exists(), 422,
            'Este insumo se usa en una receta. Quítalo de las recetas antes de eliminarlo.');
        \App\Models\Tenant\Recipe::where('product_id', $product->id)->get()->each->delete();
        $product->delete();

        return response()->noContent();
    }

    /**
     * Manual inventory movement: in, out, adjust (physical count: sets the absolute value).
     * A count below what the system says is a shortage: if a responsible worker is given,
     * the missing quantity (valued at the sale price) becomes a debt on their user.
     */
    public function adjustStock(Request $request, $business, int $id)
    {
        $business = $this->business($request);
        $data = $request->validate([
            'type' => ['required', Rule::in(['in', 'out', 'adjust'])],
            'quantity' => 'required|numeric|min:0',
            'reason' => 'nullable|string|max:190',
            'responsible_user_id' => 'nullable|integer',
        ]);
        if (! empty($data['responsible_user_id'])) {
            abort_unless($data['type'] === 'adjust', 422, 'El responsable solo aplica al conteo físico.');
            $this->debts->assertMember($business, $data['responsible_user_id']);
        }

        return $this->tenantDb()->transaction(function () use ($data, $id, $request) {
            $product = Product::lockForUpdate()->findOrFail($id);
            $delta = round(match ($data['type']) {
                'in' => (float) $data['quantity'],
                'out' => -(float) $data['quantity'],
                'adjust' => (float) $data['quantity'] - $product->stock,
            }, 3);
            $product->stock = $product->stock + $delta;
            $product->save();

            StockMovement::create([
                'product_id' => $product->id, 'type' => $data['type'], 'quantity' => $delta,
                'stock_after' => $product->stock, 'reason' => $data['reason'] ?? null,
                'user_id' => $request->user()->id,
            ]);

            if ($data['type'] === 'adjust' && $delta < 0 && $product->track_stock && ! empty($data['responsible_user_id'])) {
                $short = -$delta;
                // inputs have no sale price: they are valued at cost
                $unitValue = $product->is_ingredient ? $product->cost : $product->price;
                $this->debts->open((int) $data['responsible_user_id'], 'stock_shortage',
                    "Faltante en conteo: {$short} {$product->unit} × {$product->name}", $short * $unitValue, [
                        'product_id' => $product->id, 'quantity' => $short, 'created_by' => $request->user()->id,
                        'details' => ['expected' => $product->stock - $delta, 'counted' => (float) $data['quantity'], 'unit_price' => $unitValue,
                            'items' => [['product_id' => $product->id, 'name' => $product->name, 'quantity' => $short, 'price' => $unitValue, 'total' => round($short * $unitValue, 2), 'stock_deducted' => true]]],
                    ]);
            }

            return $product->load('category');
        });
    }

    /** Merma: product lost without a sale (breakage, expiry…). Takes it out of the inventory. */
    public function waste(Request $request, $business, int $id)
    {
        $data = $request->validate([
            'quantity' => 'required|numeric|gt:0',
            'reason' => ['required', Rule::in(Waste::REASONS)],
            'notes' => 'nullable|string|max:190',
        ]);

        return $this->tenantDb()->transaction(function () use ($data, $id, $request) {
            $product = Product::lockForUpdate()->findOrFail($id);
            $qty = (float) $data['quantity'];
            if ($product->track_stock) {
                $product->stock = $product->stock - $qty;
                $product->save();
                StockMovement::create([
                    'product_id' => $product->id, 'type' => 'waste', 'quantity' => -$qty, 'stock_after' => $product->stock,
                    'reason' => 'Merma: '.($data['notes'] ?? $data['reason']), 'user_id' => $request->user()->id,
                ]);
            }

            return response()->json(Waste::create([
                'product_id' => $product->id, 'name' => $product->name, 'quantity' => $qty,
                'unit_cost' => $product->cost, 'total_cost' => round($product->cost * $qty, 2),
                'reason' => $data['reason'], 'source' => 'manual', 'stock_adjusted' => (bool) $product->track_stock,
                'notes' => $data['notes'] ?? null, 'user_id' => $request->user()->id,
            ]), 201);
        });
    }

    /** Merma history with totals. */
    public function wastes(Request $request)
    {
        $q = Waste::latest()->limit(300);
        if ($request->filled('from')) {
            $q->where('created_at', '>=', $request->date('from')->startOfDay());
        }
        if ($request->filled('to')) {
            $q->where('created_at', '<=', $request->date('to')->endOfDay());
        }
        $rows = $q->get();

        return [
            'total_cost' => round($rows->sum('total_cost'), 2),
            'by_reason' => $rows->groupBy('reason')->map(fn ($g) => ['quantity' => round($g->sum('quantity'), 3), 'cost' => round($g->sum('total_cost'), 2)]),
            'items' => $rows,
        ];
    }

    public function movements(Request $request)
    {
        $q = StockMovement::with('product:id,name')->latest()->limit(200);
        if ($request->filled('product_id')) {
            $q->where('product_id', $request->integer('product_id'));
        }

        return $q->get();
    }

    /** An input never has a recipe, and an input used by a recipe cannot become a normal product. */
    private function assertIngredientFlag(Product $product, array $data): void
    {
        // recipes and consumptions are written in this unit: changing it would silently rescale them
        if (isset($data['unit']) && $data['unit'] !== $product->unit
            && (\App\Models\Tenant\RecipeItem::where('ingredient_id', $product->id)->exists()
                || \App\Models\Tenant\ItemIngredient::where('ingredient_id', $product->id)->exists())) {
            abort(422, 'Este insumo ya se usa en recetas o consumos: no se puede cambiar su unidad de medida.');
        }

        if (! array_key_exists('is_ingredient', $data)) {
            return;
        }
        if ($data['is_ingredient'] && \App\Models\Tenant\Recipe::where('product_id', $product->id)->exists()) {
            abort(422, 'Este producto tiene receta: no puede ser un insumo.');
        }
        if (! $data['is_ingredient'] && \App\Models\Tenant\RecipeItem::where('ingredient_id', $product->id)->exists()) {
            abort(422, 'Este insumo se usa en una receta: no puede dejar de ser insumo.');
        }
    }

    private function validated(Request $request, ?int $ignoreId = null): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'category_id' => ['nullable', 'integer', $this->exists('categories')],
            'barcode' => ['nullable', 'string', 'max:64', Rule::unique('tenant.products', 'barcode')->where('business_id', app(\App\Services\TenantManager::class)->currentId())->ignore($ignoreId)],
            'price' => 'required|numeric|min:0',
            'cost' => 'nullable|numeric|min:0',
            'stock' => 'nullable|numeric',
            'min_stock' => 'nullable|numeric|min:0',
            'track_stock' => 'boolean',
            'send_to_kitchen' => 'boolean',
            'is_ingredient' => 'boolean',
            'unit' => ['nullable', Rule::in(Product::UNITS)],
            'active' => 'boolean',
            'description' => 'nullable|string|max:1000',
            'image_url' => ['nullable', 'string', 'max:500', 'regex:#^https?://#i'],
        ], ['image_url.regex' => 'La imagen debe ser una URL que empiece por https://']);

        if (empty($data['unit'])) {
            unset($data['unit']); // keeps the column's default ("u")
        }
        // an input is bought and counted, never sold or prepared
        if (! empty($data['is_ingredient'])) {
            $data['send_to_kitchen'] = false;
            $data['track_stock'] = true;
        }

        return $data;
    }
}
