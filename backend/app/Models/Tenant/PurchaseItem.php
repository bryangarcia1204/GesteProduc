<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PurchaseItem extends TenantModel
{
    public $timestamps = false;

    protected function casts(): array
    {
        return ['quantity' => 'float', 'cost' => 'float', 'total' => 'float'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
