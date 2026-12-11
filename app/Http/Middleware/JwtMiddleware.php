<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\AccesoInstitucionalService;
use App\Services\JwtService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class JwtMiddleware
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(\Illuminate\Http\Request): (\Symfony\Component\HttpFoundation\Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();

        if (empty($token)) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'Token de sesión no proporcionado. Por favor, inicie sesión.'
            ], 401);
        }

        if (JwtService::esTokenRevocado($token)) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'El token ha sido destruido al cerrar la sesión. Inicie sesión nuevamente.'
            ], 401);
        }

        $payload = JwtService::validarToken($token);

        if ($payload === null) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'Token de sesión inválido o ha expirado. Por favor, inicie sesión nuevamente.'
            ], 401);
        }

        $userId = (int) ($payload->user->id ?? 0);
        if ($userId <= 0) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'Token de sesión inválido. Por favor, inicie sesión nuevamente.',
            ], 401);
        }

        $user = User::select([
            'id',
            'nombres',
            'apellidos',
            'correo_institucional',
            'rol',
            'estado',
            'password_cambiada_at',
        ])->find($userId);
        if ($user === null) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'La cuenta asociada a la sesión ya no existe.',
            ], 401);
        }

        if ($user->password_cambiada_at !== null) {
            $tokenIat = (int) ($payload->iat ?? 0);
            if ($tokenIat < (int) $user->password_cambiada_at->timestamp) {
                return response()->json([
                    'status' => 'error',
                    'exito' => false,
                    'codigo' => 'SESION_EXPIRADA_PASSWORD',
                    'mensaje' => 'Tu sesión caducó tras un cambio de contraseña. Inicia sesión nuevamente.',
                ], 401);
            }
        }

        $acceso = AccesoInstitucionalService::validarAccesoActivo($user, true);
        if (!$acceso['permitido']) {
            return response()->json([
                'status' => 'error',
                'exito' => false,
                'codigo' => $acceso['codigo'],
                'mensaje' => $acceso['mensaje'],
            ], $acceso['status']);
        }

        // Adjuntar datos del usuario autenticado y modelo vigente a la solicitud
        $request->attributes->set('jwt_payload', $payload);
        $request->attributes->set('jwt_user', $payload->user ?? null);
        $request->attributes->set('jwt_db_user', $user);

        return $next($request);
    }
}
