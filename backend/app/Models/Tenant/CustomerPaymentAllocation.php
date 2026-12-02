<?php

namespace App\Models\Tenant;

/**
 * Part of a customer's abono applied to one credit order. "stage" is "open" when the order was still
 * por cobrar (the abono then counts as already paid on that order) or "paid" when it was a closed credit sale.
 */
class CustomerPaymentAllocation extends TenantModel
{
    protected function casts(): array
    {
        return ['amount' => 'float'];
    }
}
