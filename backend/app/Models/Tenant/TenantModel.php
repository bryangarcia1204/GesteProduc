<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

/** Base model for tables living in the business' dedicated database. */
abstract class TenantModel extends Model
{
    protected $connection = 'tenant';

    protected $guarded = ['id'];
}
