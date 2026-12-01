<?php

namespace App\Http\Middleware;

use App\Models\Business;
use App\Services\TenantManager;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the {business} route parameter, checks that the user belongs to it
 * and switches the "tenant" connection to its dedicated database.
 */
class IdentifyBusiness
{
    public function __construct(private TenantManager $tenants) {}

    public function handle(Request $request, Closure $next): Response
    {
        $business = $request->route('business');
        if (! $business instanceof Business) {
            $business = Business::where('slug', $business)->firstOrFail();
        }

        $user = $request->user();
        abort_if($user->isStaff() && (int) $user->business_id !== (int) $business->id, 403, 'Tu cuenta pertenece a otro negocio.');

        $membership = $business->users()->where('users.id', $request->user()->id)->first();
        abort_unless($membership, 403, 'No perteneces a este negocio.');
        abort_unless($business->status === 'active', 409, 'El negocio no está activo.');

        $this->tenants->connect($business);

        $request->attributes->set('business', $business);
        $request->attributes->set('role', $membership->pivot->role);

        return $next($request);
    }
}
