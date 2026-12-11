<?php

namespace App\Http\Controllers;

use App\Models\AsignacionSupervision;
use App\Models\Pasante;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

abstract class Controller
{
    private const ROLES_GESTION_TOTAL = [
        'vice_decano',
    ];

    private const ROLES_SUPERVISION = [
        'supervisor',
    ];

    private const ROLES_AUTORIZADOS_SUPERVISION = [
        'supervisor',
        'vice_decano',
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

        $dbUser = $request->attributes->get('jwt_db_user');
        if ($dbUser instanceof User && (int) $dbUser->id === (int) $jwtUser->id) {
            return strtolower(trim((string) $dbUser->rol));
        }

        $rolBd = User::whereKey((int) $jwtUser->id)->value('rol');
        $rol = $rolBd ?? ($jwtUser->rol ?? '');

        return strtolower(trim((string) $rol));
    }

    /**
     * Indica si el usuario autenticado posee acceso institucional global (vice_decano / admin).
     */
    protected function esAdminOVicedecano(Request $request): bool
    {
        return in_array($this->obtenerRolUsuarioJwt($request), self::ROLES_GESTION_TOTAL, true);
    }

    /**
     * Indica si el usuario autenticado es supervisor de pasantías.
     */
    protected function esSupervisor(Request $request): bool
    {
        return in_array($this->obtenerRolUsuarioJwt($request), self::ROLES_SUPERVISION, true);
    }

    /**
     * Indica si el usuario autenticado posee un rol autorizado de supervisión o administración.
     */
    protected function esUsuarioPrivilegiado(Request $request): bool
    {
        return in_array($this->obtenerRolUsuarioJwt($request), self::ROLES_AUTORIZADOS_SUPERVISION, true);
    }

    /**
     * Devuelve los user_id de pasantes actualmente asignados a un supervisor
     * usando asignaciones_supervision (estado = 'activa') como fuente de verdad.
     *
     * @return list<int>
     */
    protected function obtenerUserIdsAsignadosASupervisor(int $supervisorUserId): array
    {
        if ($supervisorUserId <= 0) {
            return [];
        }

        return AsignacionSupervision::query()
            ->join('pasantes', 'pasantes.id', '=', 'asignaciones_supervision.pasante_id')
            ->where('asignaciones_supervision.supervisor_id', $supervisorUserId)
            ->where('asignaciones_supervision.estado', 'activa')
            ->pluck('pasantes.user_id')
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Devuelve los id de ficha pasante actualmente asignados a un supervisor
     * usando asignaciones_supervision (estado = 'activa') como fuente de verdad.
     *
     * @return list<int>
     */
    protected function obtenerPasanteIdsAsignadosASupervisor(int $supervisorUserId): array
    {
        if ($supervisorUserId <= 0) {
            return [];
        }

        return AsignacionSupervision::where('supervisor_id', $supervisorUserId)
            ->where('estado', 'activa')
            ->pluck('pasante_id')
            ->map(static fn ($id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Regla central de supervisión sobre otro usuario:
     * vice_decano = todos; supervisor = solo asignaciones activas actuales.
     */
    protected function puedeSupervisarUsuario(Request $request, int $targetUserId): bool
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null || $targetUserId <= 0) {
            return false;
        }

        if ($this->esAdminOVicedecano($request)) {
            return true;
        }

        if ($this->esSupervisor($request)) {
            return AsignacionSupervision::query()
                ->join('pasantes', 'pasantes.id', '=', 'asignaciones_supervision.pasante_id')
                ->where('pasantes.user_id', $targetUserId)
                ->where('asignaciones_supervision.supervisor_id', $authUserId)
                ->where('asignaciones_supervision.estado', 'activa')
                ->exists();
        }

        return false;
    }

    /**
     * Regla central única de acceso a recursos de un propietario ($ownerId):
     * estudiante = lo suyo; supervisor = asignados actuales; vice_decano/admin = todos.
     */
    protected function puedeAccederARecurso(Request $request, int $ownerId): bool
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return false;
        }

        if ($authUserId === $ownerId) {
            return true;
        }

        return $this->puedeSupervisarUsuario($request, $ownerId);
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
