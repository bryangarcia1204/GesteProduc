<?php

namespace App\Models\Tenant;

class CashMovement extends TenantModel
{
    /** Every movement records who registered it (the user of the request, unless the caller set one). */
    protected static function booted(): void
    {
        parent::booted();

        static::creating(function (CashMovement $movement) {
            $movement->user_id ??= auth()->id();
        });
    }

    protected function casts(): array
    {
        return ['amount' => 'float'];
    }
}
