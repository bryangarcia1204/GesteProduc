<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireRole
{
    public function handle(Request $request, Closure $next, string ...$roles): Response
    {
        abort_unless(in_array($request->attributes->get('role'), $roles, true), 403, 'No tienes permiso para esta acción.');

        return $next($request);
    }
}
