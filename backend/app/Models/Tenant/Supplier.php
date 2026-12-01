<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Supplier extends TenantModel
{
    public function purchases(): HasMany
    {
        return $this->hasMany(Purchase::class);
    }
}
