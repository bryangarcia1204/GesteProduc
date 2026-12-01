<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Main-platform endpoints (create businesses, list them, domains…) are only
 * for GesteProduc accounts. Staff accounts work inside their business only.
 */
class PlatformAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if($request->user()?->isStaff(), 403, 'Las cuentas de trabajador solo pueden usarse dentro de su negocio.');

        return $next($request);
    }
}
