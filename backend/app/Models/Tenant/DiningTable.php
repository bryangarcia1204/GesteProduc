<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DiningTable extends TenantModel
{
    protected $table = 'dining_tables';

    public function openOrder()
    {
        return $this->hasOne(Order::class, 'table_id')->where('status', 'open');
    }
}
