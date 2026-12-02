<?php

namespace App\Models\Tenant;

class DiningTable extends TenantModel
{
    protected $table = 'dining_tables';

    /**
     * Manual state set by an owner/admin: the table cannot be reserved nor opened
     * (broken, being repaired, kept aside...). The other values of the column
     * (free / occupied / reserved) are written by the system and the live state
     * is computed from the open order and the reservations.
     */
    public const OUT_OF_SERVICE = 'out_of_service';

    public function isOutOfService(): bool
    {
        return $this->status === self::OUT_OF_SERVICE;
    }

    public function openOrder()
    {
        return $this->hasOne(Order::class, 'table_id')->where('status', 'open');
    }
}
