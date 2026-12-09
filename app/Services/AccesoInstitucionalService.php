<?php

namespace App\Services;

use App\Models\PersonalAdministrativo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AccesoInstitucionalService
{
    public const REGEX_CORREO_UGB = '/^[a-z0-9._%+-]+@ugb\.edu\.sv$/';

    public const ROLES_ESTUDIANTE = ['estudiante', 'pasante'];

    public const ROLES_ADMINISTRATIVOS = ['supervisor', 'vice_decano'];

    public const ROLES_PERMITIDOS = ['estudiante', 'pasante', 'supervisor', 'vice_decano'];

    public static function normalizarCorreo(?string $correo): string
    {
        return strtolower(trim((string) $correo));
    }

    public static function esCorreoInstitucional(?string $correo): bool
    {
        $normalizado = self::normalizarCorreo($correo);

        return $normalizado !== '' && preg_match(self::REGEX_CORREO_UGB, $normalizado) === 1;
    }

    private const COLUMNAS_PERSONAL_MINIMAS = [
        'id',
        'user_id',
        'titulo',
        'nombres',
        'apellidos',
        'correo_institucional',
        'cargo',
        'rol',
        'estado',
        'facultad',
        'telefono',
    ];

    public static function buscarPersonalPorCorreo(string $correoNormalizado): ?PersonalAdministrativo
    {
        return PersonalAdministrativo::select(self::COLUMNAS_PERSONAL_MINIMAS)
            ->whereRaw('LOWER(TRIM(correo_institucional)) = ?', [$correoNormalizado])
            ->first();
    }

    public static function buscarPersonalPorUsuario(User $user): ?PersonalAdministrativo
    {
        $personal = $user->relationLoaded('personalAdministrativo')
            ? $user->personalAdministrativo
            : PersonalAdministrativo::select(self::COLUMNAS_PERSONAL_MINIMAS)
                ->where('user_id', $user->id)
                ->first();

        if ($personal === null && !empty($user->correo_institucional)) {
            $personal = self::buscarPersonalPorCorreo(self::normalizarCorreo($user->correo_institucional));
        }

        $user->setRelation('personalAdministrativo', $personal);

        return $personal;
    }

    public static function esPersonalActivo(object $personal): bool
    {
        return strtolower(trim((string) ($personal->estado ?? ''))) === 'activo';
    }

    public static function resolverRolAdministrativoValido(object $personal): ?string
    {
        $rol = strtolower(trim((string) ($personal->rol ?: $personal->cargo ?: '')));

        return in_array($rol, self::ROLES_ADMINISTRATIVOS, true) ? $rol : null;
    }

    public static function estudianteTieneAccesoActivo(User $user): bool
    {
        $correo = self::normalizarCorreo($user->correo_institucional);
        $codigo = $correo !== '' ? (explode('@', $correo)[0] ?? '') : '';

        $resultado = DB::selectOne(
            "SELECT (
                EXISTS (SELECT 1 FROM pasantes WHERE user_id = ? AND LOWER(TRIM(estado)) = 'en_proceso')
                OR EXISTS (
                    SELECT 1 FROM pasantes p
                    INNER JOIN estudiantes e ON e.id = p.estudiante_id
                    WHERE p.user_id = ? AND e.es_estudiante_activo = ?
                )
                OR EXISTS (
                    SELECT 1 FROM estudiantes e
                    WHERE e.es_estudiante_activo = ?
                      AND (
                          LOWER(TRIM(e.correo_secundario)) = ?
                          OR LOWER(TRIM(e.correo_principal)) = ?
                          OR LOWER(TRIM(e.codigo_estudiante)) = ?
                      )
                )
            ) AS activo",
            [$user->id, $user->id, true, true, $correo, $correo, $codigo]
        );

        return (bool) ($resultado->activo ?? false);
    }

    /**
     * Valida que el usuario esté activo, tenga rol permitido y cumpla con su padrón vigente.
     *
     * @return array{permitido: bool, status?: int, codigo?: string, mensaje?: string, personal: ?PersonalAdministrativo, rol?: string}
     */
    public static function validarAccesoActivo(User $user, bool $sincronizarRol = true): array
    {
        if (strtolower(trim((string) $user->estado)) !== 'activo') {
            return [
                'permitido' => false,
                'status' => 403,
                'codigo' => 'CUENTA_INACTIVA',
                'mensaje' => 'La cuenta no se encuentra activa en el sistema.',
                'personal' => null,
            ];
        }

        $rolActual = strtolower(trim((string) $user->rol));

        if (!in_array($rolActual, self::ROLES_PERMITIDOS, true)) {
            return [
                'permitido' => false,
                'status' => 403,
                'codigo' => 'CUENTA_INACTIVA',
                'mensaje' => 'El rol asignado a esta cuenta no tiene acceso autorizado en el sistema.',
                'personal' => null,
            ];
        }

        if (in_array($rolActual, self::ROLES_ADMINISTRATIVOS, true)) {
            $personal = self::buscarPersonalPorUsuario($user);
            if ($personal === null || !self::esPersonalActivo($personal)) {
                return [
                    'permitido' => false,
                    'status' => 403,
                    'codigo' => 'CUENTA_INACTIVA',
                    'mensaje' => 'La cuenta administrativa no se encuentra activa en el padrón del sistema.',
                    'personal' => $personal,
                ];
            }

            $rolPadron = self::resolverRolAdministrativoValido($personal);
            if ($rolPadron === null) {
                return [
                    'permitido' => false,
                    'status' => 403,
                    'codigo' => 'CUENTA_INACTIVA',
                    'mensaje' => 'El rol registrado en personal administrativo no es válido para acceder.',
                    'personal' => $personal,
                ];
            }

            if ($sincronizarRol && $rolPadron !== $rolActual) {
                $user->rol = $rolPadron;
                $user->save();
                Log::info('Rol de usuario actualizado según padrón de personal administrativo.', [
                    'user_id' => $user->id,
                    'rol_anterior' => $rolActual,
                    'rol_nuevo' => $rolPadron,
                ]);
            }

            return [
                'permitido' => true,
                'personal' => $personal,
                'rol' => $rolPadron,
            ];
        }

        if (!self::estudianteTieneAccesoActivo($user)) {
            return [
                'permitido' => false,
                'status' => 403,
                'codigo' => 'CUENTA_INACTIVA',
                'mensaje' => 'La cuenta estudiantil no se encuentra activa en el sistema académico ni tiene pasantía en proceso.',
                'personal' => null,
            ];
        }

        return [
            'permitido' => true,
            'personal' => null,
            'rol' => $rolActual,
        ];
    }
}
