<?php

namespace Database\Seeders;

use App\Models\AsignacionSupervision;
use App\Models\Estudiante;
use App\Models\Pasante;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class SupervisorDemoPanelSeeder extends Seeder
{
    /**
     * Puebla datos locales de prueba para el panel principal del supervisor #14:
     * título "Ing." y 24 pasantes asignados (16 completados y 8 en proceso).
     * Prohibido en producción.
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('La ejecución de seeders está deshabilitada en producción.');
        }

        $supervisor = User::find(14);
        if ($supervisor === null) {
            throw new \RuntimeException('No existe el usuario #14 en la base local.');
        }

        PersonalAdministrativo::where('user_id', $supervisor->id)
            ->update([
                'titulo' => 'Ing.',
                'facultad' => 'Facultad de Ciencias y Tecnología',
            ]);

        $vicedecanoId = User::where('rol', 'vice_decano')->value('id') ?? $supervisor->id;
        $facultad = PersonalAdministrativo::where('user_id', $supervisor->id)->value('facultad');
        $claveCompartida = Hash::make('DemoPanel2026#');

        for ($i = 1; $i <= 24; $i++) {
            $codigo = 'SMP26' . str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            $correo = strtolower($codigo) . '@ugb.edu.sv';
            $esCompletado = $i <= 16;
            $estadoPasante = $esCompletado ? 'completada' : 'en_proceso';

            $userPasante = User::firstOrCreate(
                ['correo_institucional' => $correo],
                [
                    'nombres' => 'Pasante Demo',
                    'apellidos' => "#{$i}",
                    'password' => $claveCompartida,
                    'rol' => 'estudiante',
                    'estado' => 'activo',
                ]
            );

            $estudiante = Estudiante::firstOrCreate(
                ['codigo_estudiante' => $codigo],
                [
                    'nombres' => 'Pasante Demo',
                    'apellidos' => "#{$i}",
                    'correo_principal' => $correo,
                    'correo_secundario' => $correo,
                    'es_estudiante_activo' => true,
                    'carrera' => 'Ingeniería en Sistemas y Redes Informáticas',
                ]
            );

            $pasante = Pasante::updateOrCreate(
                ['user_id' => $userPasante->id],
                [
                    'estudiante_id' => $estudiante->id,
                    'supervisor_id' => $supervisor->id,
                    'area' => 'Ingeniería en Sistemas y Redes Informáticas',
                    'tipo_pasantia' => 'interna',
                    'estado' => $estadoPasante,
                    'fase_actual' => $esCompletado ? 'Fase 4' : 'Fase 3',
                    'fase1_curriculum' => 'completado',
                    'fase2_aceptado' => 'completado',
                    'fase3_practicas' => $esCompletado ? 'completado' : 'en_revision',
                    'fase4_informe_final' => $esCompletado ? 'completado' : 'pendiente',
                    'horas_aprobadas' => $esCompletado ? 300 : 140,
                ]
            );

            AsignacionSupervision::where('pasante_id', $pasante->id)
                ->where('estado', 'activa')
                ->where('supervisor_id', '!=', $supervisor->id)
                ->update(['estado' => 'reasignada']);

            AsignacionSupervision::updateOrCreate(
                [
                    'pasante_id' => $pasante->id,
                    'estado' => 'activa',
                ],
                [
                    'supervisor_id' => $supervisor->id,
                    'asignado_por_id' => $vicedecanoId,
                    'facultad' => $facultad,
                    'fecha_asignacion' => now(),
                ]
            );
        }
    }
}
