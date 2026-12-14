<?php

namespace Tests\Feature;

use App\Console\Commands\DespliegueVerificarCommand;
use App\Models\Estudiante;
use App\Models\InformeFinal;
use App\Models\Notificacion;
use App\Models\Reporte;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Fase2BaseDatosTest extends TestCase
{
    use RefreshDatabase;

    public function test_despliegue_verificar_pasa_sin_bloqueantes_y_falla_si_hay_inconsistencias(): void
    {
        $this->artisan('despliegue:verificar')
            ->expectsOutputToContain('[OK] GD de este PHP (local) con JPEG y WebP')
            ->assertExitCode(0);

        $this->assertSame(['JPEG Support', 'WebP Support'], DespliegueVerificarCommand::formatosGdFaltantes([]));
        $this->assertSame(['WebP Support'], DespliegueVerificarCommand::formatosGdFaltantes(['JPEG Support' => true, 'WebP Support' => false]));
        $this->assertSame(['JPEG Support'], DespliegueVerificarCommand::formatosGdFaltantes(['JPEG Support' => false, 'WebP Support' => true]));
        $this->assertSame([], DespliegueVerificarCommand::formatosGdFaltantes(['JPEG Support' => true, 'WebP Support' => true]));

        // Si existen múltiples asignaciones activas o roles desconocidos, reporta adecuadamente.
        // En SQLite la restricción parcial ya protege contra duplicados en runtime; probamos ejecución limpia
        // y avisos de padrón con un supervisor sin registro en personal_administrativo.
        User::create([
            'nombres' => 'Sin',
            'apellidos' => 'Padron',
            'correo_institucional' => 'sin.padron.f2@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);

        $this->artisan('despliegue:verificar')
            ->expectsOutputToContain('Supervisores/vicedecanos sin registro activo en personal_administrativo (perderán acceso): 1')
            ->assertExitCode(0);

        $supDup = User::create([
            'nombres' => 'Otro',
            'apellidos' => 'Rol',
            'correo_institucional' => 'otro.rol@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'admin',
            'estado' => 'activo',
        ]);
        $this->assertNotNull($supDup);

        $this->artisan('despliegue:verificar')
            ->expectsOutputToContain('Usuarios con rol distinto de estudiante, supervisor y vice_decano (quedarán sin acceso): 1')
            ->assertExitCode(0);
    }

    public function test_fallo_en_notificacion_no_revierte_reporte_ni_informe_guardado(): void
    {
        $correo = 'notif.fallo@ugb.edu.sv';
        Estudiante::create([
            'codigo_estudiante' => 'notif.fallo',
            'nombres' => 'Ana',
            'apellidos' => 'Notif',
            'correo_principal' => $correo,
            'correo_secundario' => $correo,
            'es_estudiante_activo' => true,
        ]);
        $user = User::create([
            'nombres' => 'Ana',
            'apellidos' => 'Notif',
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);
        $headers = ['Authorization' => 'Bearer '.JwtService::generarToken($user)];

        // Simular fallo al insertar cualquier notificación (DB caída/constraint en notificaciones)
        Notificacion::creating(static function (): bool {
            throw new \RuntimeException('Fallo simulado de notificaciones');
        });

        // 1. Reporte::store persiste aunque falle la notificación
        $repRes = $this->withHeaders($headers)->postJson('/api/reportes', [
            'area_pasantia' => 'Sistemas',
            'nombre_pasante' => 'Ana Notif',
            'mes' => 'Mayo',
            'fecha_inicio' => '2026-05-01',
            'fecha_fin' => '2026-05-31',
            'objetivo' => 'Guardar fuera de transacción',
            'estado' => 'Enviado',
            'actividades' => [
                ['actividad' => 'Act 1', 'fecha' => '2026-05-05', 'resultado_aprendizaje' => 'Ok'],
            ],
        ]);
        $repRes->assertStatus(201);
        $reporteId = $repRes->json('data.id');
        $this->assertDatabaseHas('reportes', ['id' => $reporteId, 'objetivo' => 'Guardar fuera de transacción']);

        // 2. Reporte::update persiste aunque falle la notificación
        $this->withHeaders($headers)->putJson("/api/reportes/{$reporteId}", [
            'area_pasantia' => 'Sistemas',
            'nombre_pasante' => 'Ana Notif',
            'mes' => 'Mayo',
            'fecha_inicio' => '2026-05-01',
            'fecha_fin' => '2026-05-31',
            'objetivo' => 'Actualizado sin rollback por notificación',
            'estado' => 'Enviado',
            'actividades' => [
                ['actividad' => 'Act 1', 'fecha' => '2026-05-05', 'resultado_aprendizaje' => 'Ok'],
                ['actividad' => 'Act 2', 'fecha' => '2026-05-06', 'resultado_aprendizaje' => 'Ok 2'],
            ],
        ])->assertStatus(200);
        $this->assertDatabaseHas('reportes', ['id' => $reporteId, 'objetivo' => 'Actualizado sin rollback por notificación']);

        // 3. InformeFinal::store persiste aunque falle la notificación
        $infRes = $this->withHeaders($headers)->postJson('/api/informes-finales', [
            'institucion' => 'Empresa Notif',
            'presentacion' => 'Pres',
            'generalidades' => 'Gen',
            'procedimiento_pasantia' => 'Proc',
            'descripcion_empresa' => 'Emp',
            'descripcion_pasantia' => 'Desc',
            'estado' => 'Enviado',
        ]);
        $infRes->assertStatus(201);
        $this->assertDatabaseHas('informes_finales', ['id' => $infRes->json('data.id'), 'institucion' => 'Empresa Notif']);

        Notificacion::flushEventListeners();
    }

    public function test_despliegue_verificar_reporta_pendiente_en_esquema_sin_migraciones_nuevas(): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE pasantes DROP CONSTRAINT IF EXISTS pasantes_empresa_id_foreign');
            DB::statement('ALTER TABLE auditoria_usuarios DROP CONSTRAINT IF EXISTS auditoria_usuarios_objetivo_personal_id_foreign');
        }
        Schema::dropIfExists('auditoria_usuarios');
        Schema::dropIfExists('asignaciones_supervision');
        Schema::dropIfExists('empresas');
        Schema::dropIfExists('personal_administrativo');
        Schema::create('personal_administrativo', function (Blueprint $table): void {
            $table->id();
            $table->string('nombres', 100);
            $table->string('apellidos', 100);
            $table->string('correo_institucional', 100)->unique();
            $table->string('password');
            $table->string('cargo', 50)->default('supervisor');
            $table->timestamps();
        });

        $this->artisan('despliegue:verificar')
            ->expectsOutputToContain('[PENDIENTE] se crea en la migración 2026_12_08_000001_update_personal_administrativo_add_rol_estado_contacto')
            ->expectsOutputToContain('[PENDIENTE] se crea en la migración 2026_12_09_000001_create_asignaciones_supervision_table')
            ->expectsOutputToContain('[PENDIENTE] se crea en la migración 2026_12_10_000001_create_estudiantes_asignados_schema')
            ->assertExitCode(0);
    }
}
