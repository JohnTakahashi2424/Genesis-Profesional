<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class DeshabilitarSwaggerEnProduccion
{
    public function handle(Request $request, Closure $next): Response
    {
        if (app()->isProduction() || !config('l5-swagger.enabled', false)) {
            abort(404);
        }

        return $next($request);
    }
}
