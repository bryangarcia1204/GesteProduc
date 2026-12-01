<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CashSession extends TenantModel
{
    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'opening_amount' => 'float', 'expected_amount' => 'float', 'closing_amount' => 'float',
            'opened_at' => 'datetime', 'closed_at' => 'datetime',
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
