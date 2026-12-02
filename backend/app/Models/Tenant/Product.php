<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends TenantModel
{
    /** Units of measure of the inputs (u = unit, cda = tablespoon, cdta = teaspoon). */
    public const UNITS = ['u', 'g', 'kg', 'lb', 'oz', 'ml', 'l', 'cda', 'cdta', 'taza'];

    protected function casts(): array
    {
        return [
            'price' => 'float', 'cost' => 'float', 'stock' => 'float', 'min_stock' => 'float',
            'track_stock' => 'boolean', 'send_to_kitchen' => 'boolean', 'active' => 'boolean', 'is_ingredient' => 'boolean',
            'cost_from_recipe' => 'boolean',
        ];
    }

    public function recipes(): HasMany
    {
        return $this->hasMany(Recipe::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
