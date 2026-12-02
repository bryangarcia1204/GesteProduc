<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerPayment extends TenantModel
{
    protected function casts(): array
    {
        return ['amount' => 'float'];
    }

    /** The credit orders this abono paid. */
    public function allocations(): HasMany
    {
        return $this->hasMany(CustomerPaymentAllocation::class);
    }
}
