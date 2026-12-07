<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class Controller
{
    private const ROLES_AUTORIZADOS_SUPERVISION = [
        'supervisor',
        'vice_decano',
        'admin',
        'administrador',
    ];

    /**
     * Obtiene el objeto de usuario autenticado exclusivamente desde los atributos del JWT.
     */
    protected function obtenerUsuarioJwt(Request $request): ?object
    {
        $jwtUser = $request->attributes->get('jwt_user');
        if (!is_object($jwtUser) || empty($jwtUser->id) || !is_numeric($jwtUser->id)) {
            return null;
        }

        return $jwtUser;
    }

    /**
     * Obtiene el ID entero del usuario autenticado exclusivamente desde el JWT.
     */
    protected function obtenerUsuarioIdJwt(Request $request): ?int
    {
        $jwtUser = $this->obtenerUsuarioJwt($request);
        if ($jwtUser === null) {
            return null;
        }

        $id = (int) $jwtUser->id;
        return $id > 0 ? $id : null;
    }

    /**
     * Resuelve el rol actual del usuario autenticado (BD primero si existe, o claim del JWT).
     */
    protected function obtenerRolUsuarioJwt(Request $request): string
    {
        $jwtUser = $this->obtenerUsuarioJwt($request);
        if ($jwtUser === null) {
            return '';
        }

        $rolBd = User::whereKey((int) $jwtUser->id)->value('rol');
        $rol = $rolBd ?? ($jwtUser->rol ?? '');

        return strtolower(trim((string) $rol));
    }

    /**
     * Indica si el usuario autenticado posee un rol autorizado de supervisión o administración.
     */
    protected function esUsuarioPrivilegiado(Request $request): bool
    {
        return in_array($this->obtenerRolUsuarioJwt($request), self::ROLES_AUTORIZADOS_SUPERVISION, true);
    }

    /**
     * Indica si el usuario JWT puede consultar un recurso perteneciente a $ownerId.
     */
    protected function puedeAccederARecurso(Request $request, int $ownerId): bool
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return false;
        }

        return $authUserId === $ownerId || $this->esUsuarioPrivilegiado($request);
    }

    protected function respuestaNoAutenticado(string $mensaje = 'Usuario no autenticado.'): JsonResponse
    {
        return response()->json([
            'exito' => false,
            'status' => 'error',
            'mensaje' => $mensaje,
        ], 401);
    }

    protected function respuestaNoAutorizado(string $mensaje = 'No tienes permiso para realizar esta acción sobre este recurso.'): JsonResponse
    {
        return response()->json([
            'exito' => false,
            'status' => 'error',
            'mensaje' => $mensaje,
        ], 403);
    }
}
