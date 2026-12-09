<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ApiNoCacheMiddleware
{
    /**
     * Garantiza Cache-Control: no-store en respuestas JSON/API dinámicas,
     * excluyendo rutas binarias/versionadas de imágenes como storage o fotos de perfil.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->is('api/storage/*', 'api/perfil/foto/*')) {
            return $response;
        }

        $response->headers->set('Cache-Control', 'no-store, no-cache, must-revalidate, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
