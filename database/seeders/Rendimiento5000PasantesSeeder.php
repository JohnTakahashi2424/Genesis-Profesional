<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class Rendimiento5000PasantesSeeder extends Seeder
{
    public const TOTAL_PASANTES = 5000;

    public const REPORTES_POR_PASANTE = 10;

    /**
     * Genera 5.000 pasantes y 50.000 reportes únicamente en bases de prueba locales (p. ej. genesis_test).
     * Prohibido en producción y NO registrado en DatabaseSeeder.
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('Rendimiento5000PasantesSeeder está bloqueado en entorno production.');
        }

        $ahora = now();
        $claveHash = Hash::make('PerfTest2026#');

        $areaIds = DB::table('areas_pasantia')
            ->where('activo', true)
            ->orderBy('id')
            ->pluck('id')
            ->all();

        if (empty($areaIds)) {
            throw new \RuntimeException('El catálogo areas_pasantia está vacío.');
        }

        DB::transaction(function () use ($ahora, $claveHash, $areaIds): void {
            // 1. Vicedecano + 10 supervisores
            $viceId = (int) DB::table('users')->insertGetId([
                'nombres' => 'Vicedecano',
                'apellidos' => 'Rendimiento',
                'correo_institucional' => 'perf.vice@ugb.edu.sv',
                'password' => $claveHash,
                'rol' => 'vice_decano',
                'estado' => 'activo',
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);

            DB::table('personal_administrativo')->insert([
                'user_id' => $viceId,
                'titulo' => 'MSc.',
                'nombres' => 'Vicedecano',
                'apellidos' => 'Rendimiento',
                'correo_institucional' => 'perf.vice@ugb.edu.sv',
                'password' => $claveHash,
                'cargo' => 'Vicedecano',
                'rol' => 'vice_decano',
                'estado' => 'activo',
                'telefono' => '0000-0001',
                'direccion' => 'Campus UGB',
                'facultad' => 'Facultad de Ciencia y Tecnología',
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);

            $supervisorIds = [];
            for ($s = 1; $s <= 10; $s++) {
                $correoSup = "perf.sup{$s}@ugb.edu.sv";
                $supId = (int) DB::table('users')->insertGetId([
                    'nombres' => 'Supervisor',
                    'apellidos' => "Perf {$s}",
                    'correo_institucional' => $correoSup,
                    'password' => $claveHash,
                    'rol' => 'supervisor',
                    'estado' => 'activo',
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
                $supervisorIds[] = $supId;

                DB::table('personal_administrativo')->insert([
                    'user_id' => $supId,
                    'titulo' => 'Ing.',
                    'nombres' => 'Supervisor',
                    'apellidos' => "Perf {$s}",
                    'correo_institucional' => $correoSup,
                    'password' => $claveHash,
                    'cargo' => 'Supervisor',
                    'rol' => 'supervisor',
                    'estado' => 'activo',
                    'telefono' => '0000-0002',
                    'direccion' => 'Campus UGB',
                    'facultad' => 'Facultad de Ciencia y Tecnología',
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
            }

            // 2. 50 empresas
            $empresasFilas = [];
            for ($e = 1; $e <= 50; $e++) {
                $empresasFilas[] = [
                    'nombre' => "Empresa Perf {$e}",
                    'nombre_normalizado' => "empresa perf {$e}",
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ];
            }
            DB::table('empresas')->insert($empresasFilas);
            $empresaIds = DB::table('empresas')
                ->where('nombre_normalizado', 'like', 'empresa perf %')
                ->orderBy('id')
                ->pluck('id')
                ->all();

            // 3. 5.000 users y 5.000 estudiantes
            $usuariosFilas = [];
            $estudiantesFilas = [];
            for ($i = 1; $i <= self::TOTAL_PASANTES; $i++) {
                $cod = 'SMPF'.str_pad((string) $i, 5, '0', STR_PAD_LEFT);
                $correo = strtolower($cod).'@ugb.edu.sv';

                $usuariosFilas[] = [
                    'nombres' => "Estudiante {$i}",
                    'apellidos' => 'Rendimiento',
                    'correo_institucional' => $correo,
                    'password' => $claveHash,
                    'rol' => 'estudiante',
                    'estado' => 'activo',
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ];

                $estudiantesFilas[] = [
                    'codigo_estudiante' => $cod,
                    'nombres' => "Estudiante {$i}",
                    'apellidos' => 'Rendimiento',
                    'correo_secundario' => $correo,
                    'es_estudiante_activo' => ($i % 5) !== 0,
                    'condicion' => ($i % 5) === 0 ? 'egresado' : 'estudiante',
                    'carrera' => 'Ingeniería en Sistemas y Redes Informáticas',
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ];
            }

            foreach (array_chunk($usuariosFilas, 500) as $lote) {
                DB::table('users')->insert($lote);
            }
            foreach (array_chunk($estudiantesFilas, 500) as $lote) {
                DB::table('estudiantes')->insert($lote);
            }

            $userIdPorCorreo = DB::table('users')
                ->where('correo_institucional', 'like', 'smpf%@ugb.edu.sv')
                ->pluck('id', 'correo_institucional')
                ->all();
            $estIdPorCodigo = DB::table('estudiantes')
                ->where('codigo_estudiante', 'like', 'SMPF%')
                ->pluck('id', 'codigo_estudiante')
                ->all();

            // 4. 5.000 pasantes
            $pasantesFilas = [];
            $numSups = count($supervisorIds);
            $numEmps = count($empresaIds);
            $numAreas = count($areaIds);

            for ($i = 1; $i <= self::TOTAL_PASANTES; $i++) {
                $cod = 'SMPF'.str_pad((string) $i, 5, '0', STR_PAD_LEFT);
                $correo = strtolower($cod).'@ugb.edu.sv';
                $completado = ($i % 4) === 0;
                $supId = $supervisorIds[($i - 1) % $numSups];

                $pasantesFilas[] = [
                    'user_id' => (int) $userIdPorCorreo[$correo],
                    'estudiante_id' => (int) $estIdPorCodigo[$cod],
                    'supervisor_id' => $supId,
                    'empresa_id' => (int) $empresaIds[($i - 1) % $numEmps],
                    'area_id' => (int) $areaIds[($i - 1) % $numAreas],
                    'area_otro' => null,
                    'fecha_inicio_pasantia' => '2026-06-01',
                    'area' => 'Ingeniería en Sistemas y Redes Informáticas',
                    'tipo_pasantia' => 'interna',
                    'estado' => $completado ? 'completada' : 'en_proceso',
                    'fase_actual' => $completado ? 'Fase 4' : 'Fase 2',
                    'fase1_curriculum' => 'completado',
                    'fase2_aceptado' => 'completado',
                    'fase3_practicas' => $completado ? 'completado' : 'pendiente',
                    'fase4_informe_final' => $completado ? 'completado' : 'pendiente',
                    'horas_aprobadas' => $completado ? 300 : 120,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ];
            }

            foreach (array_chunk($pasantesFilas, 500) as $lote) {
                DB::table('pasantes')->insert($lote);
            }

            $pasantesCreados = DB::table('pasantes')
                ->whereIn('user_id', array_values($userIdPorCorreo))
                ->orderBy('id')
                ->get(['id', 'user_id', 'supervisor_id']);

            // 5. 5.000 asignaciones activas, CVs, portafolios y 50.000 reportes
            $asigFilas = [];
            $cvFilas = [];
            $portFilas = [];
            $reportesFilas = [];

            foreach ($pasantesCreados as $idx => $p) {
                $asigFilas[] = [
                    'pasante_id' => (int) $p->id,
                    'supervisor_id' => (int) $p->supervisor_id,
                    'asignado_por_id' => $viceId,
                    'facultad' => 'Facultad de Ciencia y Tecnología',
                    'estado' => 'activa',
                    'fecha_asignacion' => $ahora,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ];

                if (($idx % 2) === 0) {
                    $cvFilas[] = [
                        'usuario_id' => (int) $p->user_id,
                        'titulo_cv' => 'Desarrollador Web',
                        'sobre_mi' => 'Estudiante de ingeniería.',
                        'estado' => 'completo',
                        'created_at' => $ahora,
                        'updated_at' => $ahora,
                    ];
                    $portFilas[] = [
                        'usuario_id' => (int) $p->user_id,
                        'titulo' => 'GitHub',
                        'link_portafolio' => "https://github.com/perf-est-{$p->id}",
                        'created_at' => $ahora,
                        'updated_at' => $ahora,
                    ];
                }

                for ($r = 1; $r <= self::REPORTES_POR_PASANTE; $r++) {
                    $reportesFilas[] = [
                        'user_id' => (int) $p->user_id,
                        'pasante_id' => (int) $p->id,
                        'area_pasantia' => 'Backend',
                        'nombre_pasante' => "Estudiante {$p->id}",
                        'mes' => "Mes {$r}",
                        'fecha_inicio' => '2026-06-01',
                        'fecha_fin' => '2026-06-30',
                        'objetivo' => "Objetivo {$r}",
                        'estado' => ($r % 3) === 0 ? 'Enviado' : 'Aprobado',
                        'created_at' => $ahora,
                        'updated_at' => $ahora,
                    ];
                }

                if (count($reportesFilas) >= 2000) {
                    DB::table('reportes')->insert($reportesFilas);
                    $reportesFilas = [];
                }
            }

            if (! empty($reportesFilas)) {
                DB::table('reportes')->insert($reportesFilas);
            }
            foreach (array_chunk($asigFilas, 500) as $lote) {
                DB::table('asignaciones_supervision')->insert($lote);
            }
            foreach (array_chunk($cvFilas, 500) as $lote) {
                DB::table('curriculum_vitae')->insert($lote);
            }
            foreach (array_chunk($portFilas, 500) as $lote) {
                DB::table('portafolios')->insert($lote);
            }
        });
    }
}
