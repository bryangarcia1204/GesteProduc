<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\HasMany;

class CashSession extends TenantModel
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'opening_amount' => 'float', 'expected_amount' => 'float', 'closing_amount' => 'float',
            'opened_at' => 'datetime', 'closed_at' => 'datetime', 'close_report' => 'array',
            'has_close_report' => 'boolean', 'close_stock_shortages' => 'integer', 'close_debts_count' => 'integer',
            'close_debts_total' => 'float', 'close_skip_count' => 'boolean',
        ];
    }

    public function movements(): HasMany
    {
        return $this->hasMany(CashMovement::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }
}
