<?php

namespace Tests\Feature;

use App\Models\AsignacionSupervision;
use App\Models\CurriculumVitae;
use App\Models\Estudiante;
use App\Models\HistorialProgreso;
use App\Models\InformeFinal;
use App\Models\Notificacion;
use App\Models\Pasante;
use App\Models\PersonalAdministrativo;
use App\Models\Portafolio;
use App\Models\Reporte;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class IdorAuthorizationAuditTest extends TestCase
{
    private User $usuarioA;
    private User $usuarioB;
    private User $supervisor;
    private array $headersA;
    private array $headersB;
    private array $headersSupervisor;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->artisan('migrate');

        $correoA = 'alice.owner' . uniqid() . '@ugb.edu.sv';
        Estudiante::create([
            'codigo_estudiante' => explode('@', $correoA)[0],
            'nombres' => 'Alice',
            'apellidos' => 'Owner',
            'correo_principal' => $correoA,
            'correo_secundario' => $correoA,
            'es_estudiante_activo' => true,
        ]);
        $this->usuarioA = User::create([
            'nombres' => 'Alice',
            'apellidos' => 'Owner',
            'correo_institucional' => $correoA,
            'password' => bcrypt('Secret123*'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        $correoB = 'bob.attacker' . uniqid() . '@ugb.edu.sv';
        Estudiante::create([
            'codigo_estudiante' => explode('@', $correoB)[0],
            'nombres' => 'Bob',
            'apellidos' => 'Attacker',
            'correo_principal' => $correoB,
            'correo_secundario' => $correoB,
            'es_estudiante_activo' => true,
        ]);
        $this->usuarioB = User::create([
            'nombres' => 'Bob',
            'apellidos' => 'Attacker',
            'correo_institucional' => $correoB,
            'password' => bcrypt('Secret123*'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        $correoSup = 'carlos.sup' . uniqid() . '@ugb.edu.sv';
        $this->supervisor = User::create([
            'nombres' => 'Carlos',
            'apellidos' => 'Supervisor',
            'correo_institucional' => $correoSup,
            'password' => bcrypt('Secret123*'),
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);
        PersonalAdministrativo::create([
            'user_id' => $this->supervisor->id,
            'nombres' => 'Carlos',
            'apellidos' => 'Supervisor',
            'correo_institucional' => $correoSup,
            'cargo' => 'supervisor',
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);

        $this->headersA = ['Authorization' => 'Bearer ' . JwtService::generarToken($this->usuarioA)];
        $this->headersB = ['Authorization' => 'Bearer ' . JwtService::generarToken($this->usuarioB)];
        $this->headersSupervisor = ['Authorization' => 'Bearer ' . JwtService::generarToken($this->supervisor)];

        // Asignar usuarioA (pero no usuarioB) a este supervisor según la regla central de acceso
        $pasanteA = Pasante::create([
            'user_id' => $this->usuarioA->id,
            'supervisor_id' => $this->supervisor->id,
            'area' => 'Sistemas',
            'tipo_pasantia' => 'interna',
            'estado' => 'en_proceso',
        ]);
        AsignacionSupervision::create([
            'pasante_id' => $pasanteA->id,
            'supervisor_id' => $this->supervisor->id,
            'estado' => 'activa',
            'fecha_asignacion' => now(),
        ]);
    }

    private function crearInformeDeA(): InformeFinal
    {
        return InformeFinal::create([
            'user_id' => $this->usuarioA->id,
            'nombre_pasante' => 'Alice Owner',
            'institucion' => 'Empresa A',
            'presentacion' => 'Presentacion A',
            'generalidades' => 'Generalidades A',
            'procedimiento_pasantia' => 'Procedimiento A',
            'descripcion_empresa' => 'Descripcion Empresa A',
            'descripcion_pasantia' => 'Descripcion Pasantia A',
            'estado' => 'Borrador',
            'anexos' => [],
        ]);
    }

    private function crearCvDeA(): CurriculumVitae
    {
        return CurriculumVitae::create([
            'usuario_id' => $this->usuarioA->id,
            'titulo_cv' => 'CV_Alice',
            'nombre_completo' => 'Alice Owner',
            'estado' => 'activo',
        ]);
    }

    private function crearReporteDeA(): Reporte
    {
        return Reporte::create([
            'user_id' => $this->usuarioA->id,
            'area_pasantia' => 'Sistemas',
            'nombre_pasante' => 'Alice Owner',
            'mes' => 'Enero',
            'fecha_inicio' => '2026-01-01',
            'fecha_fin' => '2026-01-31',
            'objetivo' => 'Objetivo A',
            'estado' => 'Enviado',
        ]);
    }

    public function test_usuario_b_no_puede_ver_informe_final_de_a(): void
    {
        $informeA = $this->crearInformeDeA();

        $this->withHeaders($this->headersB)
            ->getJson("/api/informes-finales/{$informeA->id}")
            ->assertStatus(403);

        $this->withHeaders($this->headersA)
            ->getJson("/api/informes-finales/{$informeA->id}")
            ->assertStatus(200);
    }

    public function test_usuario_b_no_puede_actualizar_informe_final_de_a(): void
    {
        $informeA = $this->crearInformeDeA();

        $this->withHeaders($this->headersB)
            ->putJson("/api/informes-finales/{$informeA->id}", [
                'institucion' => 'Empresa Secuestrada por B',
            ])
            ->assertStatus(403);

        $this->withHeaders($this->headersA)
            ->putJson("/api/informes-finales/{$informeA->id}", [
                'institucion' => 'Empresa A Actualizada',
            ])
            ->assertStatus(200);
    }

    public function test_usuario_b_no_puede_eliminar_informe_final_de_a(): void
    {
        $informeA = $this->crearInformeDeA();

        $this->withHeaders($this->headersB)
            ->deleteJson("/api/informes-finales/{$informeA->id}")
            ->assertStatus(403);

        $this->withHeaders($this->headersA)
            ->deleteJson("/api/informes-finales/{$informeA->id}")
            ->assertStatus(200);
    }

    public function test_usuario_b_no_puede_crear_informe_a_nombre_de_a_y_solo_supervisor_cambia_estado(): void
    {
        $this->withHeaders($this->headersB)
            ->postJson('/api/informes-finales', [
                'user_id' => $this->usuarioA->id,
                'institucion' => 'Empresa B',
                'presentacion' => 'Pres',
                'generalidades' => 'Gen',
                'procedimiento_pasantia' => 'Proc',
                'descripcion_empresa' => 'Desc E',
                'descripcion_pasantia' => 'Desc P',
            ])
            ->assertStatus(403);

        $informeA = $this->crearInformeDeA();

        // Ni el propio estudiante ni otro estudiante pueden aprobar/cambiar estado
        $this->withHeaders($this->headersA)
            ->patchJson("/api/informes-finales/{$informeA->id}/estado", ['estado' => 'Aprobado'])
            ->assertStatus(403);

        $this->withHeaders($this->headersB)
            ->patchJson("/api/informes-finales/{$informeA->id}/estado", ['estado' => 'Aprobado'])
            ->assertStatus(403);

        // Supervisor si puede consultar y cambiar estado
        $this->withHeaders($this->headersSupervisor)
            ->getJson("/api/informes-finales/{$informeA->id}")
            ->assertStatus(200);

        $this->withHeaders($this->headersSupervisor)
            ->patchJson("/api/informes-finales/{$informeA->id}/estado", ['estado' => 'Aprobado'])
            ->assertStatus(200)
            ->assertJsonPath('data.estado', 'Aprobado');
    }

    public function test_usuario_b_no_puede_obtener_portafolio_de_a_por_usuario_id(): void
    {
        Portafolio::create([
            'usuario_id' => $this->usuarioA->id,
            'titulo' => 'GitHub de Alice',
            'link_portafolio' => 'https://github.com/alice',
        ]);

        $this->withHeaders($this->headersB)
            ->getJson("/api/portafolio/obtener/{$this->usuarioA->id}")
            ->assertStatus(403);

        $this->withHeaders($this->headersA)
            ->getJson("/api/portafolio/obtener/{$this->usuarioA->id}")
            ->assertStatus(200);

        $this->withHeaders($this->headersSupervisor)
            ->getJson("/api/portafolio/obtener/{$this->usuarioA->id}")
            ->assertStatus(200);
    }

    public function test_usuario_b_no_puede_actualizar_ni_eliminar_portafolio_de_a(): void
    {
        $portafolioA = Portafolio::create([
            'usuario_id' => $this->usuarioA->id,
            'titulo' => 'GitHub de Alice',
            'link_portafolio' => 'https://github.com/alice',
        ]);

        $this->withHeaders($this->headersB)
            ->putJson("/api/portafolio/{$portafolioA->id}", [
                'titulo' => 'Secuestrado',
                'link' => 'https://evil.example',
            ])
            ->assertStatus(403);

        $this->withHeaders($this->headersB)
            ->deleteJson("/api/portafolio/{$portafolioA->id}")
            ->assertStatus(403);

        $this->withHeaders($this->headersA)
            ->putJson("/api/portafolio/{$portafolioA->id}", [
                'titulo' => 'GitHub Alice Editado',
                'link' => 'https://github.com/alice-dev',
            ])
            ->assertStatus(200);

        $this->withHeaders($this->headersA)
            ->deleteJson("/api/portafolio/{$portafolioA->id}")
            ->assertStatus(200);
    }

    public function test_usuario_b_no_puede_sobrescribir_portafolio_de_a_via_guardar_con_usuario_id(): void
    {
        Portafolio::create([
            'usuario_id' => $this->usuarioA->id,
            'titulo' => 'GitHub de Alice',
            'link_portafolio' => 'https://github.com/alice',
        ]);

        $this->withHeaders($this->headersB)
            ->postJson('/api/portafolio/guardar', [
                'usuario_id' => $this->usuarioA->id,
                'titulo' => 'Secuestrado por B',
                'link_portafolio' => 'https://attacker.example',
            ])
            ->assertStatus(403);

        $portafolioA = Portafolio::where('usuario_id', $this->usuarioA->id)->first();
        $this->assertEquals('https://github.com/alice', $portafolioA?->link_portafolio);

        // El propietario si puede usar /api/portafolio/guardar (incluso omitiendo usuario_id)
        $this->withHeaders($this->headersA)
            ->postJson('/api/portafolio/guardar', [
                'titulo' => 'GitHub Alice',
                'link_portafolio' => 'https://github.com/alice-propio',
            ])
            ->assertStatus(200);
    }

    public function test_usuario_b_no_puede_obtener_cv_de_a_por_usuario_id(): void
    {
        $this->crearCvDeA();

        $this->withHeaders($this->headersB)
            ->getJson("/api/cv/obtener/{$this->usuarioA->id}")
            ->assertStatus(403);

        $this->withHeaders($this->headersA)
            ->getJson("/api/cv/obtener/{$this->usuarioA->id}")
            ->assertStatus(200)
            ->assertJsonPath('tiene_cv', true);

        $this->withHeaders($this->headersSupervisor)
            ->getJson("/api/cv/obtener/{$this->usuarioA->id}")
            ->assertStatus(200)
            ->assertJsonPath('tiene_cv', true);
    }

    public function test_usuario_b_no_puede_guardar_cv_a_nombre_de_a_con_usuario_id_ni_cv_id(): void
    {
        $cvA = $this->crearCvDeA();

        $this->withHeaders($this->headersB)
            ->postJson('/api/cv/guardar', [
                'usuario_id' => $this->usuarioA->id,
                'titulo_cv' => 'CV_Falsificado_Por_B',
                'perfil' => ['nombre' => 'Bob Falsificado'],
            ])
            ->assertStatus(403);

        $this->withHeaders($this->headersB)
            ->postJson('/api/cv/guardar', [
                'cv_id' => $cvA->id,
                'titulo_cv' => 'CV_Robado_Por_B',
                'perfil' => ['nombre' => 'Bob'],
            ])
            ->assertStatus(403);

        $cvAActual = CurriculumVitae::where('usuario_id', $this->usuarioA->id)->first();
        $this->assertEquals('CV_Alice', $cvAActual?->titulo_cv);
    }

    public function test_usuario_b_no_puede_eliminar_cv_de_a(): void
    {
        $cvA = $this->crearCvDeA();

        $this->withHeaders($this->headersB)
            ->deleteJson("/api/cv/eliminar/{$cvA->id}")
            ->assertStatus(403);

        $this->withHeaders($this->headersA)
            ->deleteJson("/api/cv/eliminar/{$cvA->id}")
            ->assertStatus(200);
    }

    public function test_usuario_b_no_puede_crear_portafolio_a_nombre_de_a_via_store_con_usuario_id(): void
    {
        $response = $this->withHeaders($this->headersB)
            ->postJson('/api/portafolio', [
                'usuario_id' => $this->usuarioA->id,
                'titulo' => 'Intento B en store',
                'link' => 'https://bob.example',
            ]);

        $response->assertStatus(201);
        $this->assertEquals($this->usuarioB->id, $response->json('data.usuario_id'));
        $this->assertEquals(0, Portafolio::where('usuario_id', $this->usuarioA->id)->count());
    }

    public function test_usuario_b_no_puede_ver_actualizar_ni_eliminar_reporte_de_a_y_solo_supervisor_cambia_estado(): void
    {
        $reporteA = $this->crearReporteDeA();

        $this->withHeaders($this->headersB)
            ->getJson("/api/reportes/{$reporteA->id}")
            ->assertStatus(403);

        $this->withHeaders($this->headersB)
            ->putJson("/api/reportes/{$reporteA->id}", [
                'area_pasantia' => 'Sistemas',
                'nombre_pasante' => 'Bob',
                'mes' => 'Enero',
                'fecha_inicio' => '2026-01-01',
                'fecha_fin' => '2026-01-31',
                'objetivo' => 'Modificado por B',
            ])
            ->assertStatus(403);

        $this->withHeaders($this->headersB)
            ->deleteJson("/api/reportes/{$reporteA->id}")
            ->assertStatus(403);

        $this->withHeaders($this->headersB)
            ->postJson('/api/reportes', [
                'user_id' => $this->usuarioA->id,
                'area_pasantia' => 'Sistemas',
                'nombre_pasante' => 'Bob',
                'mes' => 'Febrero',
                'fecha_inicio' => '2026-02-01',
                'fecha_fin' => '2026-02-28',
                'objetivo' => 'Inyectado',
                'actividades' => [
                    ['actividad' => 'Act 1', 'fecha' => '2026-02-10', 'resultado_aprendizaje' => 'Res 1'],
                ],
            ])
            ->assertStatus(403);

        // Estudiante no puede cambiar estado, supervisor si
        $this->withHeaders($this->headersA)
            ->patchJson("/api/reportes/{$reporteA->id}/estado", ['estado' => 'Aprobado'])
            ->assertStatus(403);

        $this->withHeaders($this->headersSupervisor)
            ->getJson("/api/reportes/{$reporteA->id}")
            ->assertStatus(200);

        $this->withHeaders($this->headersSupervisor)
            ->patchJson("/api/reportes/{$reporteA->id}/estado", ['estado' => 'Aprobado'])
            ->assertStatus(200)
            ->assertJsonPath('data.estado', 'Aprobado');

        // Propietario puede ver, actualizar y eliminar su reporte
        $this->withHeaders($this->headersA)
            ->getJson("/api/reportes/{$reporteA->id}")
            ->assertStatus(200);

        $this->withHeaders($this->headersA)
            ->deleteJson("/api/reportes/{$reporteA->id}")
            ->assertStatus(200);
    }

    public function test_notificaciones_exigen_jwt_en_contador_y_restringen_creacion_y_mutacion_ajena(): void
    {
        $notifA = Notificacion::create([
            'user_id' => $this->usuarioA->id,
            'titulo' => 'Aviso para Alice',
            'mensaje' => 'Contenido privado',
            'tipo' => 'general',
        ]);

        // Contador sin JWT debe fallar con 401 aunque envie query/header
        $this->withHeaders(['X-User-Id' => $this->usuarioA->id])
            ->getJson("/api/notificaciones/contador?user_id={$this->usuarioA->id}&correo={$this->usuarioA->correo_institucional}")
            ->assertStatus(401);

        // Con JWT de B devuelve solo el contador de B (0), ignorando ?user_id de A
        $this->withHeaders(array_merge($this->headersB, ['X-User-Id' => $this->usuarioA->id]))
            ->getJson("/api/notificaciones/contador?user_id={$this->usuarioA->id}")
            ->assertStatus(200)
            ->assertJsonPath('user_id', $this->usuarioB->id)
            ->assertJsonPath('no_leidas_count', 0);

        // Con JWT de A devuelve el contador de A (1)
        $this->withHeaders($this->headersA)
            ->getJson('/api/notificaciones/contador')
            ->assertStatus(200)
            ->assertJsonPath('user_id', $this->usuarioA->id)
            ->assertJsonPath('no_leidas_count', 1);

        // B no puede marcar leida ni eliminar notificacion de A
        $this->withHeaders($this->headersB)
            ->patchJson("/api/notificaciones/{$notifA->id}/leer")
            ->assertStatus(403);

        $this->withHeaders($this->headersB)
            ->deleteJson("/api/notificaciones/{$notifA->id}")
            ->assertStatus(403);

        // B (estudiante) no puede crear notificaciones para A
        $this->withHeaders($this->headersB)
            ->postJson('/api/notificaciones', [
                'user_id' => $this->usuarioA->id,
                'titulo' => 'Spam de B',
                'mensaje' => 'Mensaje no autorizado',
            ])
            ->assertStatus(403);

        // Supervisor si puede notificar a A
        $this->withHeaders($this->headersSupervisor)
            ->postJson('/api/notificaciones', [
                'user_id' => $this->usuarioA->id,
                'titulo' => 'Revision',
                'mensaje' => 'Revisar reporte mensual',
            ])
            ->assertStatus(201);
    }

    public function test_pasante_estado_exige_jwt_y_bloquea_idor_por_user_id_y_correo(): void
    {
        // (a) Sin JWT retorna 401 aunque envie query de A
        $this->getJson("/api/pasante/estado?user_id={$this->usuarioA->id}&correo={$this->usuarioA->correo_institucional}")
            ->assertStatus(401);

        // (b) B consulta sin ?user_id -> ve unicamente el estado de B
        $this->withHeaders($this->headersB)
            ->getJson('/api/pasante/estado')
            ->assertStatus(200)
            ->assertJsonPath('usuario.id', $this->usuarioB->id)
            ->assertJsonPath('pasantia.user_id', $this->usuarioB->id);

        // (c) B intenta ?user_id=A o ?correo=A -> 403
        $this->withHeaders($this->headersB)
            ->getJson("/api/pasante/estado?user_id={$this->usuarioA->id}")
            ->assertStatus(403);

        $this->withHeaders($this->headersB)
            ->getJson('/api/pasante/estado?correo=' . urlencode($this->usuarioA->correo_institucional))
            ->assertStatus(403);

        $this->withHeaders($this->headersB)
            ->getJson("/api/pasante/estado?user_id={$this->usuarioB->id}&correo=" . urlencode($this->usuarioA->correo_institucional))
            ->assertStatus(403);

        // (d) Supervisor consulta ?user_id=A -> 200 con estado de A
        $this->withHeaders($this->headersSupervisor)
            ->getJson("/api/pasante/estado?user_id={$this->usuarioA->id}")
            ->assertStatus(200)
            ->assertJsonPath('usuario.id', $this->usuarioA->id)
            ->assertJsonPath('pasantia.user_id', $this->usuarioA->id);

        // (e) A consulta con su propio ?user_id=A y su correo -> 200 con estado de A
        $this->withHeaders($this->headersA)
            ->getJson("/api/pasante/estado?user_id={$this->usuarioA->id}&correo=" . urlencode($this->usuarioA->correo_institucional))
            ->assertStatus(200)
            ->assertJsonPath('usuario.id', $this->usuarioA->id)
            ->assertJsonPath('pasantia.user_id', $this->usuarioA->id);
    }

    public function test_historial_progreso_aisla_index_store_y_destroy_entre_usuarios(): void
    {
        $registroA = HistorialProgreso::create([
            'user_id' => $this->usuarioA->id,
            'categoria' => 'reportes',
            'titulo' => 'Progreso privado de Alice',
            'descripcion' => 'Actividad de Alice',
            'fecha_exacta' => now(),
            'progreso' => 30,
        ]);

        // B intenta listar historial pasando ?user_id=A -> debe ver 0 items (solo los de B)
        $this->withHeaders($this->headersB)
            ->getJson("/api/historial-progreso?user_id={$this->usuarioA->id}")
            ->assertStatus(200)
            ->assertJsonPath('exito', true)
            ->assertJsonPath('total', 0)
            ->assertJsonCount(0, 'items');

        // B crea un registro enviando user_id=A en el body -> el registro se crea para B, no para A
        $storeRes = $this->withHeaders($this->headersB)
            ->postJson('/api/historial-progreso', [
                'user_id' => $this->usuarioA->id,
                'categoria' => 'reportes',
                'titulo' => 'Actividad creada por Bob',
                'progreso' => 20,
            ]);
        $storeRes->assertStatus(201)
            ->assertJsonPath('data.user_id', $this->usuarioB->id);

        // B intenta eliminar el registro de A -> 404 y el registro de A permanece intacto
        $this->withHeaders($this->headersB)
            ->deleteJson("/api/historial-progreso/{$registroA->id}")
            ->assertStatus(404);
        $this->assertDatabaseHas('historial_progreso', ['id' => $registroA->id, 'user_id' => $this->usuarioA->id]);

        // A si ve su propio registro
        $this->withHeaders($this->headersA)
            ->getJson('/api/historial-progreso')
            ->assertStatus(200)
            ->assertJsonPath('total', 1);
    }

    public function test_notificaciones_index_no_expone_notificaciones_de_a_a_b_ni_con_query_user_id(): void
    {
        Notificacion::create([
            'user_id' => $this->usuarioA->id,
            'titulo' => 'Notificacion privada de Alice',
            'mensaje' => 'Solo para Alice',
            'tipo' => 'general',
        ]);

        // B consulta GET /api/notificaciones?user_id=A -> no ve la notificacion de A
        $this->withHeaders($this->headersB)
            ->getJson("/api/notificaciones?user_id={$this->usuarioA->id}")
            ->assertStatus(200)
            ->assertJsonPath('exito', true)
            ->assertJsonPath('total', 0)
            ->assertJsonPath('no_leidas_count', 0)
            ->assertJsonCount(0, 'items');

        // A si ve su propia notificacion
        $this->withHeaders($this->headersA)
            ->getJson('/api/notificaciones')
            ->assertStatus(200)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('no_leidas_count', 1)
            ->assertJsonCount(1, 'items');
    }

    public function test_cv_eliminar_tolera_fallo_de_filesystem_al_borrar_archivo_fisico(): void
    {
        $cv = CurriculumVitae::create([
            'usuario_id' => $this->usuarioA->id,
            'titulo_cv' => 'CV con ruta invalida',
            'nombre_completo' => 'Alice Owner',
            'ruta_archivo' => '../escape.pdf',
        ]);

        // Debe capturar FilesystemException (PathTraversalDetected) sin romper la eliminacion del registro
        $this->withHeaders($this->headersA)
            ->deleteJson("/api/cv/eliminar/{$cv->id}")
            ->assertStatus(200);

        $this->assertDatabaseMissing('curriculum_vitae', ['id' => $cv->id]);
    }
}
