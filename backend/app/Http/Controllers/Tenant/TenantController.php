<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Tenant\CashSession;
use Illuminate\Http\Request;
use App\Services\TenantManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

abstract class TenantController extends Controller
{
    protected function business(Request $request): Business
    {
        return $request->attributes->get('business');
    }

    /** "exists" rule limited to the current business (the table is shared with its siblings). */
    protected function exists(string $table): \Illuminate\Validation\Rules\Exists
    {
        return Rule::exists('tenant.'.$table, 'id')->where('business_id', app(TenantManager::class)->currentId());
    }

    /** Next order number of this business (the owner's database shares ids among its businesses). */
    protected function nextOrderNumber(): int
    {
        $tm = app(TenantManager::class);
        $row = $tm->settings()->where('key', 'order_seq')->lockForUpdate()->first();
        if (! $row) {
            // first use (or a consolidated business): continue after the highest numeric code
            $max = \App\Models\Tenant\Order::pluck('code')->map(fn ($c) => (int) $c)->max() ?? 0;
            $tm->settings()->insert(['business_id' => $tm->currentId(), 'key' => 'order_seq', 'value' => (string) ($max + 1)]);

            return $max + 1;
        }
        $next = (int) $row->value + 1;
        $tm->settings()->where('key', 'order_seq')->update(['value' => (string) $next]);

        return $next;
    }

    protected function tenantDb()
    {
        return DB::connection('tenant');
    }

    protected function openCashSession(): ?CashSession
    {
        return CashSession::whereNull('closed_at')->latest('opened_at')->first();
    }
}
