<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CustomerPayment extends TenantModel
{
    protected function casts(): array
    {
        return ['amount' => 'float'];
    }
}
