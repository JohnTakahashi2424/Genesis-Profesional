<?php

namespace App\Services;

use App\Models\Estudiante;
use App\Models\PersonalAdministrativo;
use App\Models\User;

class PersonalAdministrativoService
{
    public const MAX_NOMBRES = 100;

    public const MAX_APELLIDOS = 100;

    public const MAX_CORREO = 100;

    public const MAX_FACULTAD = 150;

    public const MAX_TITULO = 20;

    public const ESTADOS_PERMITIDOS = ['activo', 'inactivo'];

    /**
     * Valida y normaliza entradas para crear o actualizar personal_administrativo.
     *
     * @param  array<string, mixed>  $entrada
     * @return array{
     *     ok: bool,
     *     errores?: array<string, list<string>>,
     *     mensaje?: string,
     *     datos?: array{
     *         nombres: string,
     *         apellidos: string,
     *         correo: string,
     *         rol: string,
     *         estado: string,
     *         tiene_facultad: bool,
     *         facultad: ?string,
     *         tiene_titulo: bool,
     *         titulo: ?string
     *     }
     * }
     */
    public function validarYNormalizar(
        array $entrada,
        bool $exigirUnicidadPersonal = false,
        ?int $ignorarPersonalId = null
    ): array {
        $errores = [];

        $nombres = trim((string) preg_replace('/\s+/', ' ', (string) ($entrada['nombres'] ?? '')));
        $apellidos = trim((string) preg_replace('/\s+/', ' ', (string) ($entrada['apellidos'] ?? '')));
        $correoRaw = (string) ($entrada['correo'] ?? '');
        $rol = strtolower(trim((string) ($entrada['rol'] ?? '')));
        $estado = array_key_exists('estado', $entrada)
            ? strtolower(trim((string) ($entrada['estado'] ?? '')))
            : 'activo';

        if ($nombres === '' || mb_strlen($nombres) > self::MAX_NOMBRES) {
            $errores['nombres'][] = 'El campo nombres es obligatorio y no puede superar '.self::MAX_NOMBRES.' caracteres.';
        }

        if ($apellidos === '' || mb_strlen($apellidos) > self::MAX_APELLIDOS) {
            $errores['apellidos'][] = 'El campo apellidos es obligatorio y no puede superar '.self::MAX_APELLIDOS.' caracteres.';
        }

        if (
            $correoRaw === ''
            || preg_match('/\s/', $correoRaw) === 1
            || $correoRaw !== strtolower($correoRaw)
            || mb_strlen($correoRaw) > self::MAX_CORREO
            || ! AccesoInstitucionalService::esCorreoInstitucional($correoRaw)
            || filter_var($correoRaw, FILTER_VALIDATE_EMAIL) === false
        ) {
            $errores['correo'][] = 'El correo debe estar en minúsculas, sin espacios, pertenecer exactamente a @ugb.edu.sv y no superar '.self::MAX_CORREO.' caracteres.';
        }

        if (! in_array($rol, AccesoInstitucionalService::ROLES_ADMINISTRATIVOS, true)) {
            $errores['rol'][] = 'El rol debe ser exactamente "supervisor" o "vice_decano".';
        }

        if (! in_array($estado, self::ESTADOS_PERMITIDOS, true)) {
            $errores['estado'][] = 'El estado debe ser "activo" o "inactivo".';
        }

        $tieneFacultad = array_key_exists('facultad', $entrada) && $entrada['facultad'] !== null;
        $facultad = $tieneFacultad ? trim((string) preg_replace('/\s+/', ' ', (string) $entrada['facultad'])) : null;
        if ($tieneFacultad && $facultad !== '' && mb_strlen($facultad) > self::MAX_FACULTAD) {
            $errores['facultad'][] = 'La facultad no puede superar '.self::MAX_FACULTAD.' caracteres.';
        }

        $tieneTitulo = array_key_exists('titulo', $entrada) && $entrada['titulo'] !== null;
        $titulo = $tieneTitulo ? trim((string) preg_replace('/\s+/', ' ', (string) $entrada['titulo'])) : null;
        if ($tieneTitulo && $titulo !== '' && mb_strlen($titulo) > self::MAX_TITULO) {
            $errores['titulo'][] = 'El título no puede superar '.self::MAX_TITULO.' caracteres.';
        }

        if ($errores === []) {
            $existeEnEstudiantes = Estudiante::whereRaw('LOWER(TRIM(correo_principal)) = ?', [$correoRaw])
                ->orWhereRaw('LOWER(TRIM(correo_secundario)) = ?', [$correoRaw])
                ->exists();

            if ($existeEnEstudiantes) {
                $errores['correo'][] = 'El correo pertenece a un estudiante registrado en el padrón de estudiantes. No puede agregarse como personal administrativo.';
            }
        }

        if ($errores === [] && $exigirUnicidadPersonal) {
            $queryDuplicado = PersonalAdministrativo::query()
                ->whereRaw('LOWER(TRIM(correo_institucional)) = ?', [$correoRaw]);

            if ($ignorarPersonalId !== null && $ignorarPersonalId > 0) {
                $queryDuplicado->where('id', '!=', $ignorarPersonalId);
            }

            if ($queryDuplicado->exists()) {
                $errores['correo'][] = 'Ya existe un miembro de personal administrativo registrado con ese correo institucional.';
            }
        }

        if ($errores !== []) {
            $primerMensaje = collect($errores)->flatten()->first() ?? 'Datos inválidos para personal administrativo.';

            return [
                'ok' => false,
                'errores' => $errores,
                'mensaje' => (string) $primerMensaje,
            ];
        }

        return [
            'ok' => true,
            'datos' => [
                'nombres' => $nombres,
                'apellidos' => $apellidos,
                'correo' => $correoRaw,
                'rol' => $rol,
                'estado' => $estado,
                'tiene_facultad' => $tieneFacultad,
                'facultad' => $facultad === '' ? null : $facultad,
                'tiene_titulo' => $tieneTitulo,
                'titulo' => $titulo === '' ? null : $titulo,
            ],
        ];
    }

    /**
     * Persiste un registro nuevo o existente en personal_administrativo vinculando su usuario si existe.
     *
     * @param  array<string, mixed>  $datos
     */
    public function guardarPersonal(
        array $datos,
        ?PersonalAdministrativo $existente = null,
        bool $sincronizarCuentaUsuario = false
    ): PersonalAdministrativo {
        $personal = $existente ?? new PersonalAdministrativo;
        $userVinculado = User::whereRaw('LOWER(TRIM(correo_institucional)) = ?', [$datos['correo']])->first();

        $personal->nombres = $datos['nombres'];
        $personal->apellidos = $datos['apellidos'];
        $personal->correo_institucional = $datos['correo'];
        $personal->rol = $datos['rol'];
        $personal->cargo = $datos['rol'];
        $personal->estado = $datos['estado'];

        if (! empty($datos['tiene_facultad'])) {
            $personal->facultad = $datos['facultad'];
        }
        if (! empty($datos['tiene_titulo'])) {
            $personal->titulo = $datos['titulo'];
        }
        if ($userVinculado !== null) {
            $personal->user_id = $userVinculado->id;

            if ($sincronizarCuentaUsuario) {
                $userVinculado->rol = $datos['rol'];
                $userVinculado->estado = $datos['estado'];
                $userVinculado->save();
            }
        }

        $personal->save();

        return $personal;
    }

    /**
     * Verifica si existe al menos otro vice_decano activo en el sistema excluyendo al indicado.
     */
    public function existeOtroVicedecanoActivo(int $excluirUserId = 0, int $excluirPersonalId = 0): bool
    {
        $otroUserActivo = User::query()
            ->when($excluirUserId > 0, fn ($q) => $q->where('id', '!=', $excluirUserId))
            ->whereRaw("LOWER(TRIM(rol)) = 'vice_decano'")
            ->whereRaw("LOWER(TRIM(estado)) = 'activo'")
            ->lockForUpdate()
            ->exists();

        if ($otroUserActivo) {
            return true;
        }

        return PersonalAdministrativo::query()
            ->when($excluirPersonalId > 0, fn ($q) => $q->where('id', '!=', $excluirPersonalId))
            ->when($excluirUserId > 0, fn ($q) => $q->where(function ($sub) use ($excluirUserId): void {
                $sub->whereNull('user_id')->orWhere('user_id', '!=', $excluirUserId);
            }))
            ->whereRaw("LOWER(TRIM(rol)) = 'vice_decano'")
            ->whereRaw("LOWER(TRIM(estado)) = 'activo'")
            ->whereNotNull('user_id')
            ->lockForUpdate()
            ->exists();
    }
}
