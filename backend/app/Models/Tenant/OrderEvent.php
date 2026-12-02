<?php

namespace App\Models\Tenant;

/**
 * One entry of the audit trail of an order: an edit after marchar, a kitchen state change,
 * a recipe variation, a cancellation or the payment (who, when, from → to, why).
 */
class OrderEvent extends TenantModel
{
    public const UPDATED_AT = null;

    protected function casts(): array
    {
        return ['data' => 'array', 'created_at' => 'datetime'];
    }
}
