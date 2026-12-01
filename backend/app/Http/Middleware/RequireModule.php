<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Blocks endpoints of modules not enabled for the business type. */
class RequireModule
{
    public function handle(Request $request, Closure $next, string ...$modules): Response
    {
        $business = $request->attributes->get('business');
        foreach ($modules as $module) {
            if ($business->hasModule($module)) {
                return $next($request);
            }
        }
        abort(404, 'Módulo no disponible para este tipo de negocio.');
    }
}
