<?php

namespace App\Console\Commands;

use App\Models\Estudiante;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use App\Services\AccesoInstitucionalService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AgregarPersonalAdministrativoCommand extends Command
{
    private const MAX_NOMBRES = 100;

    private const MAX_APELLIDOS = 100;

    private const MAX_CORREO = 100;

    private const MAX_FACULTAD = 150;

    private const MAX_TITULO = 20;

    protected $signature = 'personal:agregar
        {--nombres= : Nombres del miembro de personal administrativo}
        {--apellidos= : Apellidos del miembro de personal administrativo}
        {--correo= : Correo institucional @ugb.edu.sv (minúsculas, sin espacios)}
        {--rol= : Rol permitido (supervisor o vice_decano)}
        {--facultad= : Facultad opcional (máx. 150 caracteres)}
        {--titulo= : Título académico opcional, ej. Ing. o MSc. (máx. 20 caracteres)}
        {--force : Omite la confirmación interactiva}';

    protected $description = 'Registra o actualiza de forma repetible un miembro activo en personal_administrativo.';

    public function handle(): int
    {
        $datos = $this->validarEntradas();
        if ($datos === null) {
            return self::FAILURE;
        }

        $existeEnEstudiantes = Estudiante::whereRaw('LOWER(TRIM(correo_principal)) = ?', [$datos['correo']])
            ->orWhereRaw('LOWER(TRIM(correo_secundario)) = ?', [$datos['correo']])
            ->exists();

        if ($existeEnEstudiantes) {
            $this->error('El correo pertenece a un estudiante registrado en el padrón de estudiantes. No puede agregarse como personal administrativo.');

            return self::FAILURE;
        }

        $existente = PersonalAdministrativo::whereRaw('LOWER(TRIM(correo_institucional)) = ?', [$datos['correo']])->first();
        $accion = $existente !== null ? 'actualizado' : 'creado';

        if (! (bool) $this->option('force')) {
            $verb = $existente !== null ? 'actualizar' : 'crear';
            if (! $this->confirm("¿Confirmas {$verb} el registro de personal administrativo ({$datos['rol']})?")) {
                $this->warn('Operación cancelada por el usuario.');

                return self::FAILURE;
            }
        }

        $personal = DB::transaction(function () use ($datos, $existente): PersonalAdministrativo {
            $personal = $existente ?? new PersonalAdministrativo;
            $userVinculado = User::whereRaw('LOWER(TRIM(correo_institucional)) = ?', [$datos['correo']])->first();

            $personal->nombres = $datos['nombres'];
            $personal->apellidos = $datos['apellidos'];
            $personal->correo_institucional = $datos['correo'];
            $personal->rol = $datos['rol'];
            $personal->cargo = $datos['rol'];
            $personal->estado = 'activo';

            if ($datos['tiene_facultad']) {
                $personal->facultad = $datos['facultad'];
            }
            if ($datos['tiene_titulo']) {
                $personal->titulo = $datos['titulo'];
            }
            if ($userVinculado !== null) {
                $personal->user_id = $userVinculado->id;
            }

            $personal->save();

            return $personal;
        });

        Log::info('Registro administrativo gestionado mediante comando personal:agregar.', [
            'accion' => $accion,
            'personal_id' => $personal->id,
            'rol' => $personal->rol,
            'estado' => $personal->estado,
            'vinculado_usuario' => $personal->user_id !== null,
        ]);

        $this->info("Personal administrativo {$accion} correctamente (ID {$personal->id}, rol {$personal->rol}, estado activo).");

        return self::SUCCESS;
    }

    /**
     * @return array{
     *     nombres: string,
     *     apellidos: string,
     *     correo: string,
     *     rol: string,
     *     tiene_facultad: bool,
     *     facultad: ?string,
     *     tiene_titulo: bool,
     *     titulo: ?string
     * }|null
     */
    private function validarEntradas(): ?array
    {
        $nombres = trim((string) preg_replace('/\s+/', ' ', (string) $this->option('nombres')));
        $apellidos = trim((string) preg_replace('/\s+/', ' ', (string) $this->option('apellidos')));
        $correoRaw = (string) ($this->option('correo') ?? '');
        $rol = strtolower(trim((string) ($this->option('rol') ?? '')));

        if ($nombres === '' || mb_strlen($nombres) > self::MAX_NOMBRES) {
            $this->error('El campo --nombres es obligatorio y no puede superar '.self::MAX_NOMBRES.' caracteres.');

            return null;
        }

        if ($apellidos === '' || mb_strlen($apellidos) > self::MAX_APELLIDOS) {
            $this->error('El campo --apellidos es obligatorio y no puede superar '.self::MAX_APELLIDOS.' caracteres.');

            return null;
        }

        if (
            $correoRaw === ''
            || preg_match('/\s/', $correoRaw) === 1
            || $correoRaw !== strtolower($correoRaw)
            || mb_strlen($correoRaw) > self::MAX_CORREO
            || ! AccesoInstitucionalService::esCorreoInstitucional($correoRaw)
            || filter_var($correoRaw, FILTER_VALIDATE_EMAIL) === false
        ) {
            $this->error('El campo --correo debe estar en minúsculas, sin espacios, pertenecer exactamente a @ugb.edu.sv y no superar '.self::MAX_CORREO.' caracteres.');

            return null;
        }

        if (! in_array($rol, AccesoInstitucionalService::ROLES_ADMINISTRATIVOS, true)) {
            $this->error('El campo --rol debe ser exactamente "supervisor" o "vice_decano".');

            return null;
        }

        $facultadOpt = $this->option('facultad');
        $tieneFacultad = $facultadOpt !== null;
        $facultad = $tieneFacultad ? trim((string) preg_replace('/\s+/', ' ', (string) $facultadOpt)) : null;
        if ($tieneFacultad && $facultad !== '' && mb_strlen($facultad) > self::MAX_FACULTAD) {
            $this->error('El campo --facultad no puede superar '.self::MAX_FACULTAD.' caracteres.');

            return null;
        }

        $tituloOpt = $this->option('titulo');
        $tieneTitulo = $tituloOpt !== null;
        $titulo = $tieneTitulo ? trim((string) preg_replace('/\s+/', ' ', (string) $tituloOpt)) : null;
        if ($tieneTitulo && $titulo !== '' && mb_strlen($titulo) > self::MAX_TITULO) {
            $this->error('El campo --titulo no puede superar '.self::MAX_TITULO.' caracteres.');

            return null;
        }

        return [
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo' => $correoRaw,
            'rol' => $rol,
            'tiene_facultad' => $tieneFacultad,
            'facultad' => $facultad === '' ? null : $facultad,
            'tiene_titulo' => $tieneTitulo,
            'titulo' => $titulo === '' ? null : $titulo,
        ];
    }
}
