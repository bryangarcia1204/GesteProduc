<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends TenantModel
{
    protected function casts(): array
    {
        return [
            'price' => 'float', 'cost' => 'float', 'stock' => 'float', 'min_stock' => 'float',
            'track_stock' => 'boolean', 'send_to_kitchen' => 'boolean', 'active' => 'boolean',
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
