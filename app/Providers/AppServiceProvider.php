<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('auth-login', function (Request $request) {
            $correo = strtolower(trim((string) $request->input('correo', '')));
            $ip = (string) ($request->ip() ?: '0.0.0.0');

            return [
                Limit::perMinute(5)->by('login-mail:'.$correo),
                Limit::perMinute(30)->by('login-ip:'.$ip),
            ];
        });

        RateLimiter::for('auth-verificar-correo', function (Request $request) {
            $correo = strtolower(trim((string) $request->input('correo', '')));
            $ip = (string) ($request->ip() ?: '0.0.0.0');

            return [
                Limit::perMinute(10)->by('verificar-mail:'.$correo),
                Limit::perMinute(60)->by('verificar-ip:'.$ip),
            ];
        });

        RateLimiter::for('auth-enviar-codigo', function (Request $request) {
            $correo = strtolower(trim((string) $request->input('correo', '')));
            $ip = (string) ($request->ip() ?: '0.0.0.0');

            return [
                Limit::perMinute(1)->by("enviar-mail-1m:recuperacion:{$correo}"),
                Limit::perHour(5)->by("enviar-mail-1h:recuperacion:{$correo}"),
                Limit::perDay(10)->by("enviar-mail-1d:recuperacion:{$correo}"),
                Limit::perMinute(30)->by("enviar-ip:{$ip}"),
            ];
        });

        RateLimiter::for('auth-codigo-accion', function (Request $request) {
            $correo = strtolower(trim((string) $request->input('correo', '')));
            $ip = (string) ($request->ip() ?: '0.0.0.0');

            return [
                Limit::perMinute(15)->by('accion-mail:'.$correo),
                Limit::perMinute(60)->by('accion-ip:'.$ip),
            ];
        });

        RateLimiter::for('perfil-foto-subida', function (Request $request) {
            $jwtUser = $request->attributes->get('jwt_user');
            $userId = is_object($jwtUser) && ! empty($jwtUser->id) ? (int) $jwtUser->id : 0;
            $clave = $userId > 0 ? "user:{$userId}" : 'ip:'.(string) ($request->ip() ?: '0.0.0.0');

            return Limit::perMinute(10)->by('perfil-foto:'.$clave);
        });

        RateLimiter::for('ayuda-lectura', function (Request $request) {
            $jwtUser = $request->attributes->get('jwt_user');
            $userId = is_object($jwtUser) && ! empty($jwtUser->id) ? (int) $jwtUser->id : 0;
            $clave = $userId > 0 ? "user:{$userId}" : 'ip:'.(string) ($request->ip() ?: '0.0.0.0');

            return Limit::perMinute(60)->by('ayuda-lectura:'.$clave);
        });

        RateLimiter::for('ayuda-valoracion', function (Request $request) {
            $jwtUser = $request->attributes->get('jwt_user');
            $userId = is_object($jwtUser) && ! empty($jwtUser->id) ? (int) $jwtUser->id : 0;
            $clave = $userId > 0 ? "user:{$userId}" : 'ip:'.(string) ($request->ip() ?: '0.0.0.0');

            return Limit::perMinute(30)->by('ayuda-valoracion:'.$clave);
        });

        RateLimiter::for('ayuda-publica', function (Request $request) {
            $ip = (string) ($request->ip() ?: '0.0.0.0');

            return Limit::perMinute(60)->by('ayuda-publica:'.$ip);
        });

        RateLimiter::for('gestion-usuarios-lectura', function (Request $request) {
            $jwtUser = $request->attributes->get('jwt_user');
            $userId = is_object($jwtUser) && ! empty($jwtUser->id) ? (int) $jwtUser->id : 0;
            $clave = $userId > 0 ? "user:{$userId}" : 'ip:'.(string) ($request->ip() ?: '0.0.0.0');

            return Limit::perMinute(60)->by('gestion-lectura:'.$clave);
        });

        RateLimiter::for('gestion-usuarios-escritura', function (Request $request) {
            $jwtUser = $request->attributes->get('jwt_user');
            $userId = is_object($jwtUser) && ! empty($jwtUser->id) ? (int) $jwtUser->id : 0;
            $clave = $userId > 0 ? "user:{$userId}" : 'ip:'.(string) ($request->ip() ?: '0.0.0.0');

            return Limit::perMinute(30)->by('gestion-escritura:'.$clave);
        });
    }
}
