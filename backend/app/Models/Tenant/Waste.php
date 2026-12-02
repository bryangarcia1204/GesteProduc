<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Merma: product lost without a sale (breakage, expiry, preparation loss, cancelled after preparing…). */
class Waste extends TenantModel
{
    public const REASONS = ['breakage', 'expired', 'spoiled', 'prep_error', 'cancelled_order', 'other'];

    protected $table = 'wastes';

    protected function casts(): array
    {
        return ['quantity' => 'float', 'unit_cost' => 'float', 'total_cost' => 'float', 'stock_adjusted' => 'boolean'];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
