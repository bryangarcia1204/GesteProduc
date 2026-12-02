<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\ItemIngredient;
use App\Models\Tenant\Order;
use App\Models\Tenant\Product;
use App\Models\Tenant\Recipe;
use App\Models\Tenant\RecipeItem;
use App\Models\Tenant\StockMovement;
use App\Models\Tenant\Waste;
use App\Services\RecipeCosting;
use App\Services\StaffDebts;
use App\Services\TenantManager;
use App\Services\Units;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProductController extends TenantController
{
    /** Fields only the owner / admin see: what things cost (and therefore the margins). */
    private const COST_FIELDS = ['cost', 'cost_from_recipe'];

    public function __construct(private StaffDebts $debts, private RecipeCosting $costing) {}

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
        $products = $q->get();

        if (! $this->seesCosts($request)) {
            return $products->each->makeHidden(self::COST_FIELDS);
        }
        // the estimated cost of the default recipe, next to the cost the product has saved
        $recipeCosts = $this->costing->defaultCosts();

        return $products->each(fn (Product $p) => $p->setAttribute('recipe_cost', $recipeCosts[$p->id] ?? null));
    }

    public function barcode(Request $request, $business, string $code)
    {
        $product = Product::where('barcode', $code)->where('active', true)->where('is_ingredient', false)->firstOrFail();

        return $this->seesCosts($request) ? $product : $product->makeHidden(self::COST_FIELDS);
    }

    /**
     * "Usar el costo de la receta": copies the default recipe's estimated cost into the product.
     * With sync = true the product keeps following its recipe (and its ingredients' costs).
     */
    public function useRecipeCost(Request $request, $business, int $id)
    {
        $data = $request->validate(['sync' => 'boolean']);
        $product = Product::findOrFail($id);
        $recipe = Recipe::where('product_id', $product->id)->where('is_default', true)->first();
        abort_unless($recipe, 422, 'Este producto no tiene receta.');

        $product->forceFill([
            'cost' => $this->costing->cost($recipe),
            'cost_from_recipe' => $data['sync'] ?? $product->cost_from_recipe,
        ])->save();

        return $product->load('category')->setAttribute('recipe_cost', $this->costing->cost($recipe));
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
        if (array_key_exists('unit', $data) && ! $data['unit']) {
            unset($data['unit']); // no unit sent = keep it (a null would skip the unit-family guard below)
        }
        $this->assertIngredientFlag($product, $data);

        $this->tenantDb()->transaction(function () use ($product, $data, $request) {
            $product = Product::lockForUpdate()->findOrFail($product->id);
            $oldUnit = $product->unit ?: 'u';
            $newUnit = $data['unit'] ?? $oldUnit;
            if ($newUnit !== $oldUnit && Units::compatible($oldUnit, $newUnit)) {
                $data = $this->convertUnit($product, $oldUnit, $newUnit, $data, $request->user()->id);
            }
            $product->update($data);

            if ($product->cost_from_recipe) {
                $this->costing->syncProduct($product->id);
            }
            if ($product->is_ingredient && ($product->wasChanged('cost') || $newUnit !== $oldUnit)) {
                $this->costing->syncForIngredient($product->id);
            }
        });

        $product = Product::with('category')->findOrFail($id);
        $recipe = Recipe::where('product_id', $product->id)->where('is_default', true)->first();

        return $product->setAttribute('recipe_cost', $recipe ? $this->costing->cost($recipe) : null);
    }

    /**
     * An ingredient changes to another unit of its family (kg → g): the stock, the minimum and the cost
     * per unit are rescaled so they keep meaning the same. Recipe lines keep their own unit (legacy lines
     * without one take the old unit), so the recipes do not change. A cost or minimum typed in the same
     * request is taken as already written in the new unit.
     */
    private function convertUnit(Product $product, string $oldUnit, string $newUnit, array $data, int $userId): array
    {
        $factor = Units::factor($oldUnit, $newUnit); // new units per old unit
        // the inventory keeps 3 decimals: a recipe line of 0.5 g cannot be consumed from an input counted in kg
        $lines = RecipeItem::where('ingredient_id', $product->id)->get();
        foreach ($lines as $line) {
            if (! Units::fitsPrecision(Units::convert((float) $line->quantity, $line->unit ?: $oldUnit, $newUnit))) {
                abort(422, 'Una receta usa '.(float) $line->quantity.' '.($line->unit ?: $oldUnit)." de este insumo: en {$newUnit} no cabe en los 3 decimales del inventario. Usa una unidad más pequeña.");
            }
        }
        $stockBefore = (float) $product->stock;
        $product->stock = round($stockBefore * $factor, 3);

        // 6 decimals: 12.50 per kg is 0.0125 per g, 1.99 per kg is 0.00199 per g (4 decimals would round it)
        if (! array_key_exists('cost', $data) || abs((float) $data['cost'] - (float) $product->cost) < 0.0000001) {
            $data['cost'] = round((float) $product->cost / $factor, 6);
        }
        if (! array_key_exists('min_stock', $data) || abs((float) $data['min_stock'] - (float) $product->min_stock) < 0.0001) {
            $data['min_stock'] = round((float) $product->min_stock * $factor, 3);
        }
        RecipeItem::where('ingredient_id', $product->id)->whereNull('unit')->update(['unit' => $oldUnit]);

        if ($product->track_stock) {
            StockMovement::create([
                'product_id' => $product->id, 'type' => 'adjust', 'quantity' => 0, 'stock_after' => $product->stock,
                'reason' => "Cambio de unidad: {$stockBefore} {$oldUnit} = {$product->stock} {$newUnit}", 'user_id' => $userId,
            ]);
        }

        return $data;
    }

    public function destroy($business, int $id)
    {
        $product = Product::findOrFail($id);
        abort_if(RecipeItem::where('ingredient_id', $product->id)->exists(), 422,
            'Este insumo se usa en una receta. Quítalo de las recetas antes de eliminarlo.');
        Recipe::where('product_id', $product->id)->get()->each->delete();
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
                'product_id' => $product->id, 'name' => $product->name, 'quantity' => $qty, 'unit' => $product->unit ?: 'u',
                'unit_cost' => $product->cost, 'total_cost' => round($product->cost * $qty, 2),
                'reason' => $data['reason'], 'source' => 'manual', 'stock_adjusted' => (bool) $product->track_stock,
                'notes' => $data['notes'] ?? null, 'user_id' => $request->user()->id,
            ]), 201);
        });
    }

    /**
     * Merma of a date range (default: the current month). The totals are aggregated in the
     * database over the whole range; only the rows are paginated. Quantities are added up per
     * reason AND unit (kg plus units means nothing), the cost per reason.
     */
    public function wastes(Request $request)
    {
        $data = $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:200',
        ]);
        $to = ! empty($data['to']) ? $request->date('to')->endOfDay() : now()->endOfDay();
        $from = ! empty($data['from']) ? $request->date('from')->startOfDay() : $to->copy()->startOfMonth();
        if ($from->gt($to)) {
            [$from, $to] = [$to->copy()->startOfDay(), $from->copy()->endOfDay()];
        }
        $range = fn () => Waste::query()->whereBetween((new Waste)->qualifyColumn('created_at'), [$from, $to]);

        // each row keeps the unit it was recorded in (a later kg → g change does not re-label it);
        // rows without one fall back to the product's current unit
        $unitSql = "COALESCE(NULLIF(wastes.unit, ''), NULLIF(products.unit, ''), 'u')";
        $groups = $range()->leftJoin('products', 'products.id', '=', 'wastes.product_id')
            ->selectRaw("wastes.reason as reason, {$unitSql} as unit, COUNT(*) as n, SUM(wastes.quantity) as quantity, SUM(wastes.total_cost) as cost")
            ->groupBy('wastes.reason')->groupByRaw($unitSql)->toBase()->get();

        $byReason = [];
        foreach ($groups as $g) {
            $byReason[$g->reason] ??= ['count' => 0, 'cost' => 0.0, 'units' => []];
            $byReason[$g->reason]['count'] += (int) $g->n;
            $byReason[$g->reason]['cost'] += (float) $g->cost;
            $byReason[$g->reason]['units'][] = ['unit' => $g->unit, 'quantity' => round((float) $g->quantity, 3), 'count' => (int) $g->n, 'cost' => round((float) $g->cost, 2)];
        }
        foreach ($byReason as &$r) {
            $r['cost'] = round($r['cost'], 2);
        }
        unset($r);
        uasort($byReason, fn ($a, $b) => $b['cost'] <=> $a['cost']);

        $count = array_sum(array_column($byReason, 'count'));
        $perPage = (int) ($data['per_page'] ?? 50);
        $lastPage = max(1, (int) ceil($count / $perPage));
        $page = min((int) ($data['page'] ?? 1), $lastPage);
        $rows = $range()->orderByDesc('created_at')->orderByDesc('id')->forPage($page, $perPage)->get();

        // the cancelled order is shown by its code, not by its internal id
        $codes = Order::whereIn('id', $rows->pluck('order_id')->filter()->unique())->pluck('code', 'id');
        $units = Product::whereIn('id', $rows->whereNull('unit')->pluck('product_id')->filter()->unique())->pluck('unit', 'id');
        $rows->each(fn (Waste $w) => $w->setAttribute('order_code', $w->order_id ? ($codes[$w->order_id] ?? null) : null)
            ->setAttribute('unit', $w->unit ?: (($units[$w->product_id] ?? null) ?: 'u')));

        return [
            'from' => $from->toDateString(), 'to' => $to->toDateString(),
            'total_cost' => round(array_sum(array_column($byReason, 'cost')), 2),
            'count' => $count,
            'by_reason' => (object) $byReason,
            'items' => $rows,
            'page' => $page, 'per_page' => $perPage, 'last_page' => $lastPage,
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

    private function seesCosts(Request $request): bool
    {
        return in_array($request->attributes->get('role'), ['owner', 'admin'], true);
    }

    /** An input never has a recipe, and an input used by a recipe cannot become a normal product. */
    private function assertIngredientFlag(Product $product, array $data): void
    {
        // within a family (kg ↔ g, l ↔ ml) the unit converts; to another family (kg → ml) it cannot once used
        if (isset($data['unit']) && $data['unit'] !== ($product->unit ?: 'u')
            && ! Units::compatible($product->unit ?: 'u', $data['unit'])
            && (RecipeItem::where('ingredient_id', $product->id)->exists()
                || ItemIngredient::where('ingredient_id', $product->id)->exists())) {
            abort(422, 'Este insumo ya se usa en recetas o consumos: solo se puede cambiar a una unidad del mismo tipo ('
                .implode(', ', Units::sameFamily($product->unit ?: 'u')).').');
        }

        if (! array_key_exists('is_ingredient', $data)) {
            return;
        }
        if ($data['is_ingredient'] && Recipe::where('product_id', $product->id)->exists()) {
            abort(422, 'Este producto tiene receta: no puede ser un insumo.');
        }
        if (! $data['is_ingredient'] && RecipeItem::where('ingredient_id', $product->id)->exists()) {
            abort(422, 'Este insumo se usa en una receta: no puede dejar de ser insumo.');
        }
    }

    private function validated(Request $request, ?int $ignoreId = null): array
    {
        $data = $request->validate([
            'name' => 'required|string|max:120',
            'category_id' => ['nullable', 'integer', $this->exists('categories')],
            'barcode' => ['nullable', 'string', 'max:64', Rule::unique('tenant.products', 'barcode')->where('business_id', app(TenantManager::class)->currentId())->ignore($ignoreId)],
            'price' => 'required|numeric|min:0',
            'cost' => 'nullable|numeric|min:0',
            'stock' => 'nullable|numeric',
            'min_stock' => 'nullable|numeric|min:0',
            'track_stock' => 'boolean',
            'send_to_kitchen' => 'boolean',
            'is_ingredient' => 'boolean',
            'cost_from_recipe' => 'boolean',
            'unit' => ['nullable', Rule::in(Product::UNITS)],
            'active' => 'boolean',
            'description' => 'nullable|string|max:1000',
            'image_url' => ['nullable', 'string', 'max:500', 'regex:#^https?://#i'],
        ], ['image_url.regex' => 'La imagen debe ser una URL que empiece por https://']);

        if (empty($data['unit'])) {
            unset($data['unit']); // keeps the column's default ("u")
        }
        if (isset($data['cost'])) {
            $data['cost'] = round((float) $data['cost'], 6); // the column keeps 6 decimals (cost per g / ml)
        }
        // an input is bought and counted, never sold or prepared
        if (! empty($data['is_ingredient'])) {
            $data['send_to_kitchen'] = false;
            $data['track_stock'] = true;
        }

        return $data;
    }
}
