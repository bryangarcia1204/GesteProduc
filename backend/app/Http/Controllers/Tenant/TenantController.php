<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Tenant\CashSession;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

abstract class TenantController extends Controller
{
    protected function business(Request $request): Business
    {
        return $request->attributes->get('business');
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
