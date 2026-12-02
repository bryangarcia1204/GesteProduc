<?php

namespace App\Models\Tenant;

use App\Services\TenantManager;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Base model for the business tables, which live in the OWNER's database next to
 * those of the owner's other businesses. Every query is filtered by the business
 * in use and every new row is stamped with it, so a business (or a partner that
 * belongs to just one) can never read or write another business' data.
 */
abstract class TenantModel extends Model
{
    protected $connection = 'tenant';

    protected $guarded = ['id', 'business_id'];

    protected static function booted(): void
    {
        static::addGlobalScope('business', function (Builder $query) {
            $query->where($query->getModel()->qualifyColumn('business_id'), app(TenantManager::class)->currentId());
        });

        static::creating(function (Model $model) {
            $model->setAttribute('business_id', app(TenantManager::class)->currentId());
        });
    }
}
