<?php

namespace App\Http\Controllers\Tenant;

use App\Models\Tenant\Product;
use App\Models\Tenant\Recipe;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Recipes of the prepared products (kitchen / bar). A product has one default recipe, which
 * is the one consumed when the order is marchada, plus optional variations the preparer can
 * switch to when an ingredient runs short.
 */
class RecipeController extends TenantController
{
    public function index(Request $request)
    {
        $q = Recipe::with('items.ingredient')->orderByDesc('is_default')->orderBy('id');
        if ($request->filled('product_id')) {
            $q->where('product_id', $request->integer('product_id'));
        }

        return $q->get()->map(fn (Recipe $r) => $this->present($r))->values();
    }

    public function store(Request $request)
    {
        $data = $this->validated($request);
        $product = Product::findOrFail($data['product_id']);
        abort_if($product->is_ingredient, 422, 'Un insumo no lleva receta.');

        $recipe = $this->tenantDb()->transaction(function () use ($data, $product) {
            // the first recipe of a product is its default one
            $isDefault = ! Recipe::where('product_id', $product->id)->exists() || ! empty($data['is_default']);
            $recipe = Recipe::create([
                'product_id' => $product->id, 'name' => $data['name'] ?? ($isDefault ? 'Receta base' : 'Variación'),
                'is_default' => false, 'prep_minutes' => $data['prep_minutes'] ?? null, 'notes' => $data['notes'] ?? null,
            ]);
            $this->syncItems($recipe, $data['items']);
            if ($isDefault) {
                $this->makeDefault($recipe);
            }

            return $recipe;
        });

        return response()->json($this->present($recipe->load('items.ingredient')), 201);
    }

    public function update(Request $request, $business, int $id)
    {
        $recipe = Recipe::findOrFail($id);
        $data = $this->validated($request, partial: true);

        $this->tenantDb()->transaction(function () use ($recipe, $data) {
            $recipe->fill(array_intersect_key($data, array_flip(['name', 'prep_minutes', 'notes'])))->save();
            if (isset($data['items'])) {
                $this->syncItems($recipe, $data['items']);
            }
            if (! empty($data['is_default'])) {
                $this->makeDefault($recipe);
            }
        });

        return $this->present($recipe->fresh()->load('items.ingredient'));
    }

    public function destroy($business, int $id)
    {
        $recipe = Recipe::findOrFail($id);

        $this->tenantDb()->transaction(function () use ($recipe) {
            $wasDefault = $recipe->is_default;
            $productId = $recipe->product_id;
            $recipe->delete(); // its lines go in cascade
            if ($wasDefault) {
                Recipe::where('product_id', $productId)->orderBy('id')->first()?->forceFill(['is_default' => true])->save();
            }
        });

        return response()->noContent();
    }

    // ---------------------------------------------------------------------

    private function validated(Request $request, bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            'product_id' => $partial ? 'prohibited' : ['required', 'integer', $this->exists('products')],
            'name' => 'nullable|string|max:80',
            'is_default' => 'boolean',
            'prep_minutes' => 'nullable|integer|min:1|max:1440',
            'notes' => 'nullable|string|max:500',
            'items' => "$req|array|min:1|max:60",
            'items.*.ingredient_id' => ['required', 'integer', $this->exists('products')],
            'items.*.quantity' => 'required|numeric|gt:0|max:1000000',
        ]);

        // only inputs (is_ingredient) can be used in a recipe, never the product itself
        if (isset($data['items'])) {
            $ids = collect($data['items'])->pluck('ingredient_id')->unique();
            if ($ids->count() !== count($data['items'])) {
                throw ValidationException::withMessages(['items' => 'Un insumo está repetido en la receta.']);
            }
            $valid = Product::whereIn('id', $ids)->where('is_ingredient', true)->count();
            if ($valid !== $ids->count()) {
                throw ValidationException::withMessages(['items' => 'Solo se pueden usar productos marcados como insumo.']);
            }
        }

        return $data;
    }

    private function syncItems(Recipe $recipe, array $items): void
    {
        $recipe->items()->delete();
        foreach ($items as $row) {
            $recipe->items()->create(['ingredient_id' => $row['ingredient_id'], 'quantity' => $row['quantity']]);
        }
    }

    /** Exactly one default recipe per product. */
    private function makeDefault(Recipe $recipe): void
    {
        Recipe::where('product_id', $recipe->product_id)->where('id', '!=', $recipe->id)->update(['is_default' => false]);
        $recipe->forceFill(['is_default' => true])->save();
    }

    private function present(Recipe $r): array
    {
        $items = $r->items->map(fn ($i) => [
            'id' => $i->id, 'ingredient_id' => $i->ingredient_id, 'name' => $i->ingredient?->name ?? '—',
            'unit' => $i->ingredient?->unit ?? 'u', 'quantity' => $i->quantity,
            'ingredient_cost' => (float) ($i->ingredient?->cost ?? 0), 'stock' => (float) ($i->ingredient?->stock ?? 0),
        ])->values();

        return [
            'id' => $r->id, 'product_id' => $r->product_id, 'name' => $r->name, 'is_default' => $r->is_default,
            'prep_minutes' => $r->prep_minutes, 'notes' => $r->notes, 'items' => $items,
            // what one unit costs to make
            'cost' => round($items->sum(fn ($i) => $i['quantity'] * $i['ingredient_cost']), 2),
        ];
    }
}
