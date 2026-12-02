<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends TenantModel
{
    protected function casts(): array
    {
        return [
            'subtotal' => 'float', 'discount' => 'float', 'total' => 'float',
            'amount_received' => 'float', 'fund_used' => 'float', 'paid_at' => 'datetime', 'fired_at' => 'datetime', 'cancelled_at' => 'datetime',
        ];
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function table(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'table_id');
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function recalculate(): void
    {
        $this->subtotal = round((float) $this->items()->sum('total'), 2);
        $this->total = max(0, round($this->subtotal - (float) $this->discount, 2));
        $this->save();
    }
}
