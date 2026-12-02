<?php

namespace App\Models\Tenant;

/** Ledger of a customer's fund (saldo a favor): deposits, withdrawals and what purchases consumed. */
class CustomerFundMovement extends TenantModel
{
    protected function casts(): array
    {
        return ['amount' => 'float'];
    }
}
