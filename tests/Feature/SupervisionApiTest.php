<?php

namespace Tests\Feature;

use App\Models\AreaPasantia;
use App\Models\AsignacionSupervision;
use App\Models\CurriculumVitae;
use App\Models\Estudiante;
use App\Models\InformeFinal;
use App\Models\Pasante;
use App\Models\PersonalAdministrativo;
use App\Models\Reporte;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SupervisionApiTest extends TestCase
{
    use RefreshDatabase;

    private function crearUsuarioConToken(string $correo, string $rol, string $nombres, string $apellidos): array
    {
        $user = User::create([
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => $rol,
            'estado' => 'activo',
        ]);

        if (in_array($rol, ['supervisor', 'vice_decano'], true)) {
            PersonalAdministrativo::create([
                'user_id' => $user->id,
                'nombres' => $nombres,
                'apellidos' => $apellidos,
                'correo_institucional' => $correo,
                'cargo' => $rol === 'vice_decano' ? 'Vicedecano' : 'Supervisor',
                'rol' => $rol,
                'estado' => 'activo',
                'telefono' => '0000-0001',
                'direccion' => 'Campus Prueba',
                'facultad' => 'Facultad de Ciencias y Tecnología',
            ]);
        } elseif ($rol === 'estudiante') {
            Estudiante::firstOrCreate(
                ['correo_secundario' => $correo],
                [
                    'codigo_estudiante' => 'SM'.str_pad((string) $user->id, 6, '0', STR_PAD_LEFT),
                    'nombres' => $nombres,
                    'apellidos' => $apellidos,
                    'correo_principal' => $correo,
                    'es_estudiante_activo' => true,
                    'carrera' => 'Sistemas',
                ]
            );
        }

        $token = JwtService::generarToken($user);

        return ['user' => $user, 'token' => $token];
    }

    private function crearPasantePrueba(string $codigo, string $correo, ?int $supervisorId = null, string $estado = 'en_proceso'): array
    {
        $user = User::create([
            'nombres' => 'Pasante',
            'apellidos' => $codigo,
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        $estudiante = Estudiante::create([
            'codigo_estudiante' => $codigo,
            'nombres' => 'Pasante',
            'apellidos' => $codigo,
            'correo_secundario' => $correo,
            'es_estudiante_activo' => true,
            'carrera' => 'Ingeniería en Sistemas y Redes Informáticas',
        ]);

        $pasante = Pasante::create([
            'user_id' => $user->id,
            'estudiante_id' => $estudiante->id,
            'supervisor_id' => $supervisorId,
            'area' => 'Desarrollo Web',
            'tipo_pasantia' => 'interna',
            'estado' => $estado,
            'fase_actual' => $estado === 'completada' ? 'Fase 4' : 'Fase 3',
            'fase1_curriculum' => 'completado',
            'fase2_aceptado' => 'completado',
            'fase3_practicas' => $estado === 'completada' ? 'completado' : 'en_revision',
            'fase4_informe_final' => $estado === 'completada' ? 'completado' : 'pendiente',
            'horas_aprobadas' => $estado === 'completada' ? 300 : 120,
        ]);

        if ($supervisorId !== null) {
            AsignacionSupervision::create([
                'pasante_id' => $pasante->id,
                'supervisor_id' => $supervisorId,
                'asignado_por_id' => $supervisorId,
                'facultad' => 'Facultad de Ciencias y Tecnología',
                'estado' => 'activa',
                'fecha_asignacion' => now(),
            ]);
        }

        return ['user' => $user, 'estudiante' => $estudiante, 'pasante' => $pasante];
    }

    public function test_rutas_supervision_requieren_autenticacion_y_rol_autorizado(): void
    {
        $this->getJson('/api/supervision/resumen')->assertStatus(401);

        $pasante = $this->crearPasantePrueba('SMTR000001', 'smtr000001@ugb.edu.sv');
        $tokenEstudiante = JwtService::generarToken($pasante['user']);

        $this->withHeader('Authorization', 'Bearer '.$tokenEstudiante)
            ->getJson('/api/supervision/resumen')
            ->assertStatus(403);
    }

    public function test_vicedecano_puede_asignar_y_reasignar_pasantes_a_supervisor(): void
    {
        $vicedecano = $this->crearUsuarioConToken('vicedecano.test@ugb.edu.sv', 'vice_decano', 'Laura', 'Vicedecana');
        $supA = $this->crearUsuarioConToken('sup.a@ugb.edu.sv', 'supervisor', 'Mario', 'Supervisor');
        $supB = $this->crearUsuarioConToken('sup.b@ugb.edu.sv', 'supervisor', 'Elena', 'Supervisora');

        $p1 = $this->crearPasantePrueba('SMTR100001', 'smtr100001@ugb.edu.sv');
        $p2 = $this->crearPasantePrueba('SMTR100002', 'smtr100002@ugb.edu.sv');

        // Supervisor común no puede asignar ni consultar lista de asignación de vicedecano
        $this->withHeader('Authorization', 'Bearer '.$supA['token'])
            ->postJson('/api/supervision/asignar', [
                'supervisor_id' => $supA['user']->id,
                'pasante_id' => $p1['pasante']->id,
            ])
            ->assertStatus(403);

        // Vicedecano consulta supervisores disponibles
        $this->withHeader('Authorization', 'Bearer '.$vicedecano['token'])
            ->getJson('/api/supervision/supervisores')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');

        $areaBackendId = AreaPasantia::where('codigo', 'backend')->value('id');

        // Vicedecano asigna ambos pasantes al supervisor A
        $this->withHeader('Authorization', 'Bearer '.$vicedecano['token'])
            ->postJson('/api/supervision/asignar', [
                'supervisor_id' => $supA['user']->id,
                'pasante_ids' => [$p1['pasante']->id, $p2['pasante']->id],
                'area_id' => $areaBackendId,
                'empresa' => 'Empresa Demo',
                'encargado_nombre' => 'Ing. Ana Ramírez',
                'fecha_inicio' => '2026-06-01',
                'observaciones' => 'Asignación ciclo I',
            ])
            ->assertStatus(200)
            ->assertJsonPath('total_asignados', 2);

        $this->assertDatabaseHas('pasantes', [
            'id' => $p1['pasante']->id,
            'supervisor_id' => $supA['user']->id,
        ]);

        $this->assertDatabaseHas('asignaciones_supervision', [
            'pasante_id' => $p1['pasante']->id,
            'supervisor_id' => $supA['user']->id,
            'asignado_por_id' => $vicedecano['user']->id,
            'estado' => 'activa',
        ]);

        // Reasignar p2 a supervisor B marca la asignación previa como reasignada
        $this->withHeader('Authorization', 'Bearer '.$vicedecano['token'])
            ->postJson('/api/supervision/asignar', [
                'supervisor_id' => $supB['user']->id,
                'pasante_id' => $p2['pasante']->id,
                'area_id' => $areaBackendId,
                'empresa' => 'Empresa Demo',
                'encargado_nombre' => 'Ing. Ana Ramírez',
                'fecha_inicio' => '2026-06-01',
            ])
            ->assertStatus(200);

        $this->assertEquals(
            1,
            AsignacionSupervision::where('pasante_id', $p2['pasante']->id)
                ->where('supervisor_id', $supA['user']->id)
                ->where('estado', 'reasignada')
                ->count()
        );

        $this->assertEquals(
            1,
            AsignacionSupervision::where('pasante_id', $p2['pasante']->id)
                ->where('supervisor_id', $supB['user']->id)
                ->where('estado', 'activa')
                ->count()
        );
    }

    public function test_supervisor_solo_ve_sus_asignados_y_metricas_reales_con_proteccion_idor(): void
    {
        $supA = $this->crearUsuarioConToken('sup.uno@ugb.edu.sv', 'supervisor', 'Emerson', 'Supervisor');
        $supB = $this->crearUsuarioConToken('sup.dos@ugb.edu.sv', 'supervisor', 'Rosa', 'Supervisora');

        // 3 pasantes para supA: 1 en proceso, 2 finalizados => 33% / 67%
        $p1 = $this->crearPasantePrueba('SMTR200001', 'smtr200001@ugb.edu.sv', $supA['user']->id, 'en_proceso');
        $this->crearPasantePrueba('SMTR200002', 'smtr200002@ugb.edu.sv', $supA['user']->id, 'completada');
        $this->crearPasantePrueba('SMTR200003', 'smtr200003@ugb.edu.sv', $supA['user']->id, 'completada');

        // 1 pasante exclusivo para supB
        $pB = $this->crearPasantePrueba('SMTR200004', 'smtr200004@ugb.edu.sv', $supB['user']->id, 'en_proceso');

        CurriculumVitae::create([
            'usuario_id' => $p1['user']->id,
            'titulo_cv' => 'CV Demo',
            'nombre_completo' => 'Pasante SMTR200001',
        ]);

        $reporteA = Reporte::create([
            'user_id' => $p1['user']->id,
            'pasante_id' => $p1['pasante']->id,
            'area_pasantia' => 'Sistemas',
            'nombre_pasante' => 'Pasante SMTR200001',
            'mes' => 'Febrero',
            'fecha_inicio' => '2026-02-01',
            'fecha_fin' => '2026-02-28',
            'objetivo' => 'Desarrollo frontend',
            'estado' => 'Enviado',
        ]);

        $reporteB = Reporte::create([
            'user_id' => $pB['user']->id,
            'pasante_id' => $pB['pasante']->id,
            'area_pasantia' => 'Redes',
            'nombre_pasante' => 'Pasante SMTR200004',
            'mes' => 'Febrero',
            'fecha_inicio' => '2026-02-01',
            'fecha_fin' => '2026-02-28',
            'objetivo' => 'Configuración switches',
            'estado' => 'Enviado',
        ]);

        $resumen = $this->withHeader('Authorization', 'Bearer '.$supA['token'])
            ->getJson('/api/supervision/resumen');

        $resumen->assertStatus(200)
            ->assertJsonPath('resumen.total_asignados', 3)
            ->assertJsonPath('resumen.en_proceso', 1)
            ->assertJsonPath('resumen.finalizados', 2)
            ->assertJsonPath('resumen.porcentaje_en_proceso', 33)
            ->assertJsonPath('resumen.porcentaje_finalizados', 67)
            ->assertJsonPath('perfil.facultad', 'Facultad de Ciencias y Tecnología');

        // Lista de estudiantes solo trae los 3 asignados a supA
        $this->withHeader('Authorization', 'Bearer '.$supA['token'])
            ->getJson('/api/supervision/estudiantes')
            ->assertStatus(200)
            ->assertJsonCount(3, 'data');

        // IDOR: supA no puede consultar expediente (404 unificado) ni reportes de pB
        $this->withHeader('Authorization', 'Bearer '.$supA['token'])
            ->getJson('/api/supervision/estudiantes/'.$pB['pasante']->id)
            ->assertStatus(404);

        $this->withHeader('Authorization', 'Bearer '.$supA['token'])
            ->patchJson('/api/supervision/reportes/'.$reporteB->id.'/estado', ['estado' => 'Aprobado'])
            ->assertStatus(403);

        // supA sí puede listar y aprobar el reporte de su pasante p1
        $this->withHeader('Authorization', 'Bearer '.$supA['token'])
            ->getJson('/api/supervision/reportes')
            ->assertStatus(200)
            ->assertJsonCount(1, 'reportes')
            ->assertJsonPath('reportes.0.id', $reporteA->id);

        $this->withHeader('Authorization', 'Bearer '.$supA['token'])
            ->patchJson('/api/supervision/reportes/'.$reporteA->id.'/estado', ['estado' => 'Aprobado'])
            ->assertStatus(200);

        $this->assertDatabaseHas('reportes', [
            'id' => $reporteA->id,
            'estado' => 'Aprobado',
        ]);

        // Progreso y expediente propio sí responden correctamente
        $this->withHeader('Authorization', 'Bearer '.$supA['token'])
            ->getJson('/api/supervision/progreso')
            ->assertStatus(200)
            ->assertJsonPath('estadisticas.total_estudiantes', 3);

        $this->withHeader('Authorization', 'Bearer '.$supA['token'])
            ->getJson('/api/supervision/estudiantes/'.$p1['pasante']->id)
            ->assertStatus(200)
            ->assertJsonPath('data.tiene_cv', true);
    }

    public function test_aprobar_informe_final_actualiza_pasante_a_completada(): void
    {
        $sup = $this->crearUsuarioConToken('sup.final@ugb.edu.sv', 'supervisor', 'Luis', 'Supervisor');
        $p = $this->crearPasantePrueba('SMTR300001', 'smtr300001@ugb.edu.sv', $sup['user']->id, 'en_proceso');

        $informe = InformeFinal::create([
            'user_id' => $p['user']->id,
            'pasante_id' => $p['pasante']->id,
            'nombre_pasante' => 'Pasante SMTR300001',
            'institucion' => 'UGB Demo',
            'presentacion' => 'Presentación de prueba',
            'generalidades' => 'Generalidades de prueba',
            'procedimiento_pasantia' => 'Procedimiento de prueba',
            'descripcion_empresa' => 'Empresa de prueba',
            'descripcion_pasantia' => 'Descripción de prueba',
            'estado' => 'Enviado',
        ]);

        $this->withHeader('Authorization', 'Bearer '.$sup['token'])
            ->patchJson('/api/supervision/informes-finales/'.$informe->id.'/estado', ['estado' => 'Aprobado'])
            ->assertStatus(200);

        $this->assertDatabaseHas('pasantes', [
            'id' => $p['pasante']->id,
            'estado' => 'completada',
            'fase4_informe_final' => 'completado',
        ]);
    }
}
