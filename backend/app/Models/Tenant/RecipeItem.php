<?php

namespace App\Models\Tenant;

use App\Services\Units;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecipeItem extends TenantModel
{
    protected function casts(): array
    {
        return ['quantity' => 'float'];
    }

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    public function ingredient(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'ingredient_id');
    }

    /** The line's quantity expressed in the ingredient's current unit (the line keeps its own unit). */
    public function quantityIn(?string $ingredientUnit): float
    {
        $from = $this->unit ?: $ingredientUnit;

        return Units::compatible($from, $ingredientUnit) ? Units::convert((float) $this->quantity, $from, $ingredientUnit) : (float) $this->quantity;
    }
}
