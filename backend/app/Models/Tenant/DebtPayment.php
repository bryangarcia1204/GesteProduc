<?php

namespace App\Models\Tenant;

class DebtPayment extends TenantModel
{
    protected function casts(): array
    {
        return ['amount' => 'float'];
    }
}
