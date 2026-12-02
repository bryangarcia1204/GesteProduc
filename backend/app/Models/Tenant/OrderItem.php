<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderItem extends TenantModel
{
    protected function casts(): array
    {
        return ['price' => 'float', 'quantity' => 'float', 'total' => 'float', 'fired_at' => 'datetime', 'stock_deducted' => 'boolean', 'prep_started_at' => 'datetime'];
    }

    public function consumptions(): HasMany
    {
        return $this->hasMany(ItemIngredient::class, 'order_item_id');
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
