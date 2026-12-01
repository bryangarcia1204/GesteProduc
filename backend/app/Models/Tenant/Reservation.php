<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Reservation extends TenantModel
{
    protected function casts(): array
    {
        return ['reserved_at' => 'datetime'];
    }
}
