<?php

namespace App\Console\Commands;

use App\Models\PersonalAdministrativo;
use App\Services\PersonalAdministrativoService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AgregarPersonalAdministrativoCommand extends Command
{
    protected $signature = 'personal:agregar
        {--nombres= : Nombres del miembro de personal administrativo}
        {--apellidos= : Apellidos del miembro de personal administrativo}
        {--correo= : Correo institucional @ugb.edu.sv (minúsculas, sin espacios)}
        {--rol= : Rol permitido (supervisor o vice_decano)}
        {--facultad= : Facultad opcional (máx. 150 caracteres)}
        {--titulo= : Título académico opcional, ej. Ing. o MSc. (máx. 20 caracteres)}
        {--force : Omite la confirmación interactiva}';

    protected $description = 'Registra o actualiza de forma repetible un miembro activo en personal_administrativo.';

    public function handle(PersonalAdministrativoService $personalService): int
    {
        $validacion = $personalService->validarYNormalizar([
            'nombres' => $this->option('nombres'),
            'apellidos' => $this->option('apellidos'),
            'correo' => $this->option('correo'),
            'rol' => $this->option('rol'),
            'estado' => 'activo',
            'facultad' => $this->option('facultad'),
            'titulo' => $this->option('titulo'),
        ], exigirUnicidadPersonal: false);

        if (! $validacion['ok']) {
            $errores = $validacion['errores'] ?? [];
            if (isset($errores['rol'])) {
                $this->error('El campo --rol debe ser exactamente "supervisor" o "vice_decano".');
            } elseif (isset($errores['correo']) && str_contains($errores['correo'][0], 'estudiante')) {
                $this->error($errores['correo'][0]);
            } elseif (isset($errores['correo'])) {
                $this->error('El campo --correo debe estar en minúsculas, sin espacios, pertenecer exactamente a @ugb.edu.sv y no superar '.PersonalAdministrativoService::MAX_CORREO.' caracteres.');
            } else {
                $this->error($validacion['mensaje'] ?? 'Entradas inválidas.');
            }

            return self::FAILURE;
        }

        $datos = $validacion['datos'];
        $existente = PersonalAdministrativo::whereRaw('LOWER(TRIM(correo_institucional)) = ?', [$datos['correo']])->first();
        $accion = $existente !== null ? 'actualizado' : 'creado';

        if (! (bool) $this->option('force')) {
            $verb = $existente !== null ? 'actualizar' : 'crear';
            if (! $this->confirm("¿Confirmas {$verb} el registro de personal administrativo ({$datos['rol']})?")) {
                $this->warn('Operación cancelada por el usuario.');

                return self::FAILURE;
            }
        }

        $personal = DB::transaction(static fn () => $personalService->guardarPersonal($datos, $existente));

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
}
