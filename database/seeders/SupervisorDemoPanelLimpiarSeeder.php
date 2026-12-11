<?php

namespace Database\Seeders;

use App\Models\AsignacionSupervision;
use App\Models\Estudiante;
use App\Models\Pasante;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SupervisorDemoPanelLimpiarSeeder extends Seeder
{
    /**
     * Elimina únicamente los registros ficticios SMP26001..SMP26024 generados por
     * SupervisorDemoPanelSeeder y limpia el título demo asignado al usuario #14.
     * Prohibido en producción.
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('La ejecución de seeders está deshabilitada en producción.');
        }

        $codigos = [];
        $correos = [];
        for ($i = 1; $i <= 24; $i++) {
            $codigo = 'SMP26' . str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            $codigos[] = $codigo;
            $correos[] = strtolower($codigo) . '@ugb.edu.sv';
        }

        DB::transaction(function () use ($codigos, $correos): void {
            $userIds = User::whereIn('correo_institucional', $correos)->pluck('id')->all();
            $estudianteIds = Estudiante::whereIn('codigo_estudiante', $codigos)->pluck('id')->all();

            $pasanteIds = Pasante::whereIn('user_id', $userIds)
                ->orWhereIn('estudiante_id', $estudianteIds)
                ->pluck('id')
                ->all();

            if (!empty($pasanteIds)) {
                AsignacionSupervision::whereIn('pasante_id', $pasanteIds)->delete();
                Pasante::whereIn('id', $pasanteIds)->delete();
            }

            if (!empty($estudianteIds)) {
                Estudiante::whereIn('id', $estudianteIds)->delete();
            }

            if (!empty($userIds)) {
                User::whereIn('id', $userIds)->delete();
            }

            PersonalAdministrativo::where('user_id', 14)->update([
                'titulo' => null,
                'facultad' => null,
            ]);
        });
    }
}
