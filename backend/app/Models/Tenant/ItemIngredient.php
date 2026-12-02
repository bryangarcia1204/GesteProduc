<?php

namespace App\Models\Tenant;

/** What an order line consumed from the inventory when it was made. */
class ItemIngredient extends TenantModel
{
    protected $table = 'order_item_ingredients';

    protected function casts(): array
    {
        return ['quantity' => 'float', 'unit_cost' => 'float'];
    }
}
