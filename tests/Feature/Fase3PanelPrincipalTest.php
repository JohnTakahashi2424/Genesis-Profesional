<?php

namespace Tests\Feature;

use App\Models\AsignacionSupervision;
use App\Models\Estudiante;
use App\Models\InformeFinal;
use App\Models\Pasante;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Fase3PanelPrincipalTest extends TestCase
{
    use RefreshDatabase;

    private function crearPersonal(
        string $correo,
        string $rol,
        string $nombres,
        string $apellidos,
        ?string $titulo = null,
        ?string $facultad = null
    ): array {
        $user = User::create([
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => $rol,
            'estado' => 'activo',
        ]);

        $personal = PersonalAdministrativo::create([
            'user_id' => $user->id,
            'titulo' => $titulo,
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_institucional' => $correo,
            'cargo' => $rol === 'vice_decano' ? 'Vicedecano' : 'Supervisor',
            'rol' => $rol,
            'estado' => 'activo',
            'telefono' => '0000-0001',
            'direccion' => 'Campus Prueba',
            'facultad' => $facultad,
        ]);

        return [
            'user' => $user,
            'personal' => $personal,
            'headers' => ['Authorization' => 'Bearer ' . JwtService::generarToken($user)],
        ];
    }

    private function crearPasanteAsignado(
        string $codigo,
        ?int $supervisorId,
        string $pasanteEstado = 'en_proceso',
        string $asignacionEstado = 'activa'
    ): Pasante {
        $correo = strtolower($codigo) . '@ugb.edu.sv';
        $user = User::create([
            'nombres' => 'Pasante',
            'apellidos' => $codigo,
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        $est = Estudiante::create([
            'codigo_estudiante' => $codigo,
            'nombres' => 'Pasante',
            'apellidos' => $codigo,
            'correo_principal' => $correo,
            'correo_secundario' => $correo,
            'es_estudiante_activo' => true,
            'carrera' => 'Ingeniería en Sistemas',
        ]);

        $pasante = Pasante::create([
            'user_id' => $user->id,
            'estudiante_id' => $est->id,
            'supervisor_id' => $supervisorId,
            'area' => 'Sistemas',
            'tipo_pasantia' => 'interna',
            'estado' => $pasanteEstado,
            'fase_actual' => $pasanteEstado === 'completada' ? 'Fase 4' : 'Fase 2',
            'fase1_curriculum' => 'completado',
            'fase2_aceptado' => 'completado',
            'fase3_practicas' => $pasanteEstado === 'completada' ? 'completado' : 'pendiente',
            'fase4_informe_final' => $pasanteEstado === 'completada' ? 'completado' : 'pendiente',
        ]);

        if ($supervisorId !== null) {
            AsignacionSupervision::create([
                'pasante_id' => $pasante->id,
                'supervisor_id' => $supervisorId,
                'asignado_por_id' => $supervisorId,
                'facultad' => null,
                'estado' => $asignacionEstado,
                'fecha_asignacion' => now(),
            ]);
        }

        return $pasante;
    }

    public function test_resumen_calcula_24_8_16_con_titulo_sin_facultad_fija_y_no_store(): void
    {
        $sup = $this->crearPersonal(
            'emerson.f3@ugb.edu.sv',
            'supervisor',
            'Emerson',
            'Chavarría',
            'Ing.',
            'Facultad de Ciencias y Tecnología'
        );

        for ($i = 1; $i <= 8; $i++) {
            $this->crearPasanteAsignado("SMF30{$i}", $sup['user']->id, 'en_proceso');
        }
        for ($i = 9; $i <= 24; $i++) {
            $this->crearPasanteAsignado("SMF30{$i}", $sup['user']->id, 'completada');
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $res = $this->withHeaders($sup['headers'])->getJson('/api/supervision/resumen');

        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $res->assertStatus(200)
            ->assertJsonPath('perfil.titulo', 'Ing.')
            ->assertJsonPath('perfil.cargo', 'Supervisor')
            ->assertJsonPath('perfil.facultad', 'Facultad de Ciencias y Tecnología')
            ->assertJsonPath('resumen.total_asignados', 24)
            ->assertJsonPath('resumen.en_proceso', 8)
            ->assertJsonPath('resumen.finalizados', 16)
            ->assertJsonPath('resumen.porcentaje_asignados', 100)
            ->assertJsonPath('resumen.porcentaje_en_proceso', 33)
            ->assertJsonPath('resumen.porcentaje_finalizados', 67);

        $cacheControl = strtolower((string) $res->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertLessThanOrEqual(8, count($queries));
    }

    public function test_resumen_devuelve_ceros_sin_asignados_y_sin_facultad_ni_titulo(): void
    {
        $sup = $this->crearPersonal('vacio.f3@ugb.edu.sv', 'supervisor', 'Ana', 'Pérez', null, null);

        $res = $this->withHeaders($sup['headers'])->getJson('/api/supervision/resumen');

        $res->assertStatus(200)
            ->assertJsonPath('perfil.titulo', '')
            ->assertJsonPath('perfil.facultad', '')
            ->assertJsonPath('resumen.total_asignados', 0)
            ->assertJsonPath('resumen.en_proceso', 0)
            ->assertJsonPath('resumen.finalizados', 0)
            ->assertJsonPath('resumen.porcentaje_asignados', 0)
            ->assertJsonPath('resumen.porcentaje_en_proceso', 0)
            ->assertJsonPath('resumen.porcentaje_finalizados', 0);
    }

    public function test_aislamiento_entre_supervisores_asignaciones_inactivas_y_regla_unica_completada(): void
    {
        $supA = $this->crearPersonal('supa.f3@ugb.edu.sv', 'supervisor', 'Sup', 'A');
        $supB = $this->crearPersonal('supb.f3@ugb.edu.sv', 'supervisor', 'Sup', 'B');
        $vice = $this->crearPersonal('vice.f3@ugb.edu.sv', 'vice_decano', 'Vice', 'Decano', 'MSc.');

        // 1 de 3 finalizado => 33% finalizados, 67% en proceso (suma 100%)
        $this->crearPasanteAsignado('SMF401', $supA['user']->id, 'completada', 'activa');
        $pEnProcesoConInformeAprobado = $this->crearPasanteAsignado('SMF402', $supA['user']->id, 'en_proceso', 'activa');
        $pEnProcesoConInformeAprobado->update(['fase4_informe_final' => 'completado']);
        InformeFinal::create([
            'user_id' => $pEnProcesoConInformeAprobado->user_id,
            'pasante_id' => $pEnProcesoConInformeAprobado->id,
            'nombre_pasante' => 'Pasante SMF402',
            'institucion' => 'UGB',
            'presentacion' => 'Pres',
            'generalidades' => 'Gen',
            'procedimiento_pasantia' => 'Proc',
            'descripcion_empresa' => 'Emp',
            'descripcion_pasantia' => 'Desc',
            'estado' => 'Aprobado',
        ]);
        $this->crearPasanteAsignado('SMF403', $supA['user']->id, 'en_proceso', 'activa');

        // Asignación histórica reasignada: NO debe contarse aunque pasantes.supervisor_id siguiera igual
        $this->crearPasanteAsignado('SMF404', $supA['user']->id, 'completada', 'reasignada');

        // Pasante de supB: NO debe contarse para supA
        $this->crearPasanteAsignado('SMF405', $supB['user']->id, 'completada', 'activa');

        $resSupA = $this->withHeaders($supA['headers'])->getJson('/api/supervision/resumen');
        $resSupA->assertStatus(200)
            ->assertJsonPath('resumen.total_asignados', 3)
            ->assertJsonPath('resumen.finalizados', 1)
            ->assertJsonPath('resumen.en_proceso', 2)
            ->assertJsonPath('resumen.porcentaje_finalizados', 33)
            ->assertJsonPath('resumen.porcentaje_en_proceso', 67);

        // Vicedecano ve todos los pasantes del sistema (5 creados)
        $resVice = $this->withHeaders($vice['headers'])->getJson('/api/supervision/resumen');
        $resVice->assertStatus(200)
            ->assertJsonPath('perfil.titulo', 'MSc.')
            ->assertJsonPath('perfil.cargo', 'Vicedecano')
            ->assertJsonPath('resumen.total_asignados', 5)
            ->assertJsonPath('resumen.finalizados', 3)
            ->assertJsonPath('resumen.en_proceso', 2);

        // Cambio manual de estado bloqueado para supervisor (403) y permitido para vicedecano (200)
        $this->withHeaders($supA['headers'])
            ->patchJson("/api/supervision/estudiantes/{$pEnProcesoConInformeAprobado->id}/estado", ['estado' => 'completada'])
            ->assertStatus(403);

        $this->withHeaders($vice['headers'])
            ->patchJson("/api/supervision/estudiantes/{$pEnProcesoConInformeAprobado->id}/estado", ['estado' => 'completada'])
            ->assertStatus(200);
    }

    public function test_fuente_unica_asignaciones_supervision_y_comando_sincronizar(): void
    {
        $sup = $this->crearPersonal('unica.f3@ugb.edu.sv', 'supervisor', 'Carlos', 'Fuente');

        // Pasante creado únicamente con pasantes.supervisor_id y SIN fila en asignaciones_supervision
        $pasanteSoloColumna = $this->crearPasanteAsignado('SMF501', null, 'en_proceso');
        $pasanteSoloColumna->update(['supervisor_id' => $sup['user']->id]);

        // Antes de sincronizar: panel, listados y permisos coinciden en NO considerarlo asignado
        $this->withHeaders($sup['headers'])->getJson('/api/supervision/resumen')
            ->assertStatus(200)
            ->assertJsonPath('resumen.total_asignados', 0);

        $this->withHeaders($sup['headers'])->getJson('/api/supervision/estudiantes')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        $this->withHeaders($sup['headers'])->getJson("/api/supervision/estudiantes/{$pasanteSoloColumna->id}")
            ->assertStatus(403);

        $this->withHeaders($sup['headers'])->postJson('/api/notificaciones', [
            'user_id' => $pasanteSoloColumna->user_id,
            'titulo' => 'Aviso',
            'mensaje' => 'Sin asignacion activa',
        ])->assertStatus(403);

        // despliegue:verificar reporta la inconsistencia antes de sincronizar
        $this->artisan('despliegue:verificar')
            ->expectsOutputToContain("Pasantes con supervisor_id pero sin asignación 'activa'")
            ->assertExitCode(0);

        // Ejecutar comando repetible asignaciones:sincronizar
        $this->artisan('asignaciones:sincronizar')
            ->expectsOutputToContain('Asignaciones activas creadas: 1')
            ->assertExitCode(0);

        // Segunda ejecución idempotente: crea 0 adicionales
        $this->artisan('asignaciones:sincronizar')
            ->expectsOutputToContain('Asignaciones activas creadas: 0')
            ->assertExitCode(0);

        // Después de sincronizar: panel, listados y permisos ahora coinciden en verlo asignado
        $this->withHeaders($sup['headers'])->getJson('/api/supervision/resumen')
            ->assertStatus(200)
            ->assertJsonPath('resumen.total_asignados', 1);

        $this->withHeaders($sup['headers'])->getJson('/api/supervision/estudiantes')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->withHeaders($sup['headers'])->getJson("/api/supervision/estudiantes/{$pasanteSoloColumna->id}")
            ->assertStatus(200);

        $this->withHeaders($sup['headers'])->postJson('/api/notificaciones', [
            'user_id' => $pasanteSoloColumna->user_id,
            'titulo' => 'Aviso',
            'mensaje' => 'Ya sincronizado',
        ])->assertStatus(201);

        // Si pasantes.supervisor_id queda desincronizado respecto a la asignación activa, ambos comandos lo reportan
        $otroSup = $this->crearPersonal('otro.f3@ugb.edu.sv', 'supervisor', 'Otro', 'Sup');
        $pasanteSoloColumna->update(['supervisor_id' => $otroSup['user']->id]);

        $this->artisan('asignaciones:sincronizar')
            ->expectsOutputToContain('Discrepancias activas')
            ->assertExitCode(0);

        $this->artisan('despliegue:verificar')
            ->expectsOutputToContain("Asignaciones 'activa' cuyo supervisor_id no coincide con pasantes.supervisor_id: 1")
            ->assertExitCode(0);
    }
}
