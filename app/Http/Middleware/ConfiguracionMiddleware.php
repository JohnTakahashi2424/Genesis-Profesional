<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

class ConfiguracionMiddleware
{
    /**
     * Registra excepciones CSRF, proxies de confianza y alias de middleware de la aplicación.
     */
    public function __invoke(Middleware $middleware): void
    {
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
        );
        $middleware->validateCsrfTokens(except: [
            'api/*',
        ]);
        $middleware->alias([
            'jwt.auth' => \App\Http\Middleware\JwtMiddleware::class,
        ]);
        $middleware->api(append: [
            \App\Http\Middleware\ApiNoCacheMiddleware::class,
        ]);
    }
}
