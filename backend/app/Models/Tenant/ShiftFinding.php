<?php

namespace App\Models\Tenant;

/**
 * Something found when a shift was closed that an owner/admin has to decide on: today, an order the
 * worker left WITHOUT marchar (the worker explains why; the admin decides whether it is charged).
 */
class ShiftFinding extends TenantModel
{
    protected function casts(): array
    {
        return ['amount' => 'float', 'details' => 'array', 'decided_at' => 'datetime'];
    }
}
