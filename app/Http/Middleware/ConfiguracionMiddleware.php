<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Configuration\Middleware;

class ConfiguracionMiddleware
{
    /**
     * Registra excepciones CSRF y alias de middleware de la aplicación.
     */
    public function __invoke(Middleware $middleware): void
    {
        $middleware->validateCsrfTokens(except: [
            'api/*',
        ]);
        $middleware->alias([
            'jwt.auth' => \App\Http\Middleware\JwtMiddleware::class,
        ]);
    }
}
