<?php

namespace Tests\Feature;

use App\Http\Controllers\AuthController;
use App\Models\AsignacionSupervision;
use App\Models\CodigoRecuperacion;
use App\Models\Estudiante;
use App\Models\HistorialProgreso;
use App\Models\Notificacion;
use App\Models\Pasante;
use App\Models\Reporte;
use App\Models\User;
use App\Services\JwtService;
use Database\Factories\UserFactory;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class Lote7CharacterizationTest extends TestCase
{
    private User $estudiante;
    private array $headers;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->artisan('migrate');

        $correoEstudiante = 'laura.gomez' . uniqid() . '@ugb.edu.sv';
        Estudiante::create([
            'codigo_estudiante' => explode('@', $correoEstudiante)[0],
            'nombres' => 'Laura',
            'apellidos' => 'Gomez',
            'correo_principal' => $correoEstudiante,
            'correo_secundario' => $correoEstudiante,
            'es_estudiante_activo' => true,
        ]);

        $this->estudiante = User::create([
            'nombres' => 'Laura',
            'apellidos' => 'Gomez',
            'correo_institucional' => $correoEstudiante,
            'password' => bcrypt('Secret123*'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        $this->headers = [
            'Authorization' => 'Bearer ' . JwtService::generarToken($this->estudiante),
        ];
    }

    public function test_user_factory_unverified_mantiene_email_verified_at_nulo(): void
    {
        $raw = UserFactory::new()->unverified()->raw();

        $this->assertArrayHasKey('email_verified_at', $raw);
        $this->assertNull($raw['email_verified_at']);
    }

    public function test_bootstrap_exceptions_sigue_manejando_rutas_api_no_encontradas(): void
    {
        $this->getJson('/api/ruta-inexistente-lote7')
            ->assertStatus(404);
    }

    public function test_reporte_update_registra_eventos_de_actividad_y_evidencia_en_historial_y_notificaciones(): void
    {
        $reporte = Reporte::create([
            'user_id' => $this->estudiante->id,
            'area_pasantia' => 'Ingeniería en Sistemas',
            'nombre_pasante' => 'Laura Gomez',
            'mes' => 'Marzo',
            'fecha_inicio' => '2026-03-01',
            'fecha_fin' => '2026-03-31',
            'objetivo' => 'Objetivo inicial',
            'estado' => 'En revisión',
            'evidencias' => [],
        ]);
        $reporte->actividades()->create([
            'numero' => 1,
            'actividad' => 'Actividad inicial',
            'fecha' => '2026-03-05',
            'resultado_aprendizaje' => 'Resultado inicial',
        ]);

        $pngBase64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

        $this->withHeaders($this->headers)
            ->putJson("/api/reportes/{$reporte->id}", [
                'area_pasantia' => 'Ingeniería en Sistemas',
                'nombre_pasante' => 'Laura Gomez',
                'mes' => 'Marzo',
                'fecha_inicio' => '2026-03-01',
                'fecha_fin' => '2026-03-31',
                'objetivo' => 'Objetivo actualizado',
                'evidencias' => [$pngBase64],
                'actividades' => [
                    [
                        'actividad' => 'Actividad inicial',
                        'fecha' => '2026-03-05',
                        'resultado_aprendizaje' => 'Resultado inicial',
                    ],
                    [
                        'actividad' => 'Actividad agregada',
                        'fecha' => '2026-03-10',
                        'resultado_aprendizaje' => 'Nuevo resultado',
                    ],
                ],
            ])
            ->assertStatus(200)
            ->assertJsonPath('exito', true);

        $this->assertDatabaseHas('historial_progreso', [
            'user_id' => $this->estudiante->id,
            'categoria' => 'reportes',
            'titulo' => 'Nueva actividad agregada',
        ]);
        $this->assertDatabaseHas('historial_progreso', [
            'user_id' => $this->estudiante->id,
            'categoria' => 'anexos',
            'titulo' => 'Anexo agregado al reporte',
        ]);
        $this->assertDatabaseHas('notificaciones', [
            'user_id' => $this->estudiante->id,
            'titulo' => 'Cambios en reporte',
            'tipo' => 'reporte',
        ]);
    }

    public function test_auth_controller_recuperacion_delega_validando_requests(): void
    {
        $controller = app(AuthController::class);

        $this->assertSame(
            422,
            $this->postJson('/api/auth/verificar-codigo', [])->getStatusCode()
        );

        // Verificar que la firma del metodo en AuthController resuelve o rechaza por FormRequest sin error de tipo
        try {
            $request = Request::create('/api/auth/verificar-codigo', 'POST', []);
            app()->instance('request', $request);
            app()->call([$controller, 'verificarCodigo']);
            $this->fail('Se esperaba excepcion de validacion al enviar payload vacio.');
        } catch (HttpResponseException $e) {
            $response = $e->getResponse();
            $this->assertSame(422, $response->getStatusCode());
            $payload = json_decode((string) $response->getContent(), true);
            $this->assertArrayHasKey('errores', $payload);
            $this->assertArrayHasKey('correo', $payload['errores']);
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('correo', $e->errors());
        }
    }

    public function test_historial_progreso_registrar_conserva_valores_por_defecto_y_explicitos(): void
    {
        $porDefecto = HistorialProgreso::registrar(
            userId: $this->estudiante->id,
            categoria: 'cv',
            titulo: 'CV creado'
        );

        $this->assertSame('Ver reporte', $porDefecto->accion_texto);
        $this->assertSame(0, $porDefecto->progreso);
        $this->assertNull($porDefecto->descripcion);
        $this->assertNull($porDefecto->accion_url);
        $this->assertNotNull($porDefecto->fecha_exacta);

        $explicito = HistorialProgreso::registrar(
            $this->estudiante->id,
            'reportes',
            'Reporte enviado',
            [
                'descripcion' => 'Detalle puntual',
                'accion_texto' => 'Ir a reportes',
                'accion_url' => '/pasante/reportes',
                'progreso' => 80,
                'fecha_exacta' => '2026-04-01 10:00:00',
            ]
        );

        $this->assertSame('Detalle puntual', $explicito->descripcion);
        $this->assertSame('Ir a reportes', $explicito->accion_texto);
        $this->assertSame('/pasante/reportes', $explicito->accion_url);
        $this->assertSame(80, $explicito->progreso);
        $this->assertSame('2026-04-01 10:00:00', $explicito->fecha_exacta->format('Y-m-d H:i:s'));
    }

    public function test_notificacion_crear_conserva_valores_por_defecto_y_explicitos(): void
    {
        $porDefecto = Notificacion::crearNotificacion(
            $this->estudiante->id,
            'Aviso base',
            'Contenido base'
        );

        $this->assertSame('general', $porDefecto->tipo);
        $this->assertSame('sistema', $porDefecto->origen_tipo);
        $this->assertSame('Notificaciones', $porDefecto->remitente_nombre);
        $this->assertNull($porDefecto->remitente_id);
        $this->assertNull($porDefecto->enlace);
        $this->assertNull($porDefecto->leido_at);

        $explicita = Notificacion::crearNotificacion(
            $this->estudiante->id,
            'Aviso especifico',
            'Contenido especifico',
            [
                'tipo' => 'informe_final',
                'origen_tipo' => 'modulo_informe',
                'remitente_nombre' => 'Coordinacion',
                'remitente_id' => $this->estudiante->id,
                'enlace' => '/pasante/informe-final',
            ]
        );

        $this->assertSame('informe_final', $explicita->tipo);
        $this->assertSame('modulo_informe', $explicita->origen_tipo);
        $this->assertSame('Coordinacion', $explicita->remitente_nombre);
        $this->assertSame($this->estudiante->id, $explicita->remitente_id);
        $this->assertSame('/pasante/informe-final', $explicita->enlace);
    }

    public function test_registro_crea_notificacion_de_bienvenida_en_bd(): void
    {
        $codigo = 'usss' . random_int(100000, 999999);
        $correo = $codigo . '@ugb.edu.sv';

        Estudiante::create([
            'codigo_estudiante' => $codigo,
            'nombres' => 'Marta',
            'apellidos' => 'Pineda',
            'correo_principal' => $correo,
            'correo_secundario' => $correo,
            'es_estudiante_activo' => true,
        ]);

        $gen = CodigoRecuperacion::generarParaCorreo($correo, 'registro');

        $res = $this->postJson('/api/auth/registro', [
            'nombres' => 'Marta',
            'apellidos' => 'Pineda',
            'correo' => $correo,
            'codigo' => $gen['codigo_plano'],
            'contrasena' => 'ClaveSegura123*',
        ]);

        $res->assertStatus(201);
        $nuevoUsuario = User::where('correo_institucional', $correo)->firstOrFail();

        $this->assertDatabaseHas('notificaciones', [
            'user_id' => $nuevoUsuario->id,
            'titulo' => 'Bienvenido a Génesis Profesional',
            'tipo' => 'general',
            'origen_tipo' => 'sistema',
            'remitente_nombre' => 'Notificaciones',
        ]);
    }

    public function test_cv_nuevo_con_foto_y_actualizado_registran_filas_en_historial_progreso(): void
    {
        $pngBase64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $validPdf = 'data:application/pdf;base64,' . base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");

        $crearRes = $this->withHeaders($this->headers)->postJson('/api/cv/guardar', [
            'pdf_base64' => $validPdf,
            'titulo_cv' => 'CV Inicial',
            'perfil' => [
                'nombre' => 'Laura Gomez',
                'email' => $this->estudiante->correo_institucional,
                'fotoUrl' => $pngBase64,
            ],
        ]);
        $crearRes->assertStatus(200);
        $cvId = $crearRes->json('cv_id');

        $this->assertDatabaseHas('historial_progreso', [
            'user_id' => $this->estudiante->id,
            'categoria' => 'cv',
            'titulo' => 'Creación de cv',
            'accion_texto' => 'Ver perfil',
            'accion_url' => '/cv',
            'progreso' => 15,
        ]);
        $this->assertDatabaseHas('historial_progreso', [
            'user_id' => $this->estudiante->id,
            'categoria' => 'perfil',
            'titulo' => 'Actualización de fotografía',
            'accion_texto' => 'Ver perfil',
            'accion_url' => '/perfil',
            'progreso' => 18,
        ]);

        $this->withHeaders($this->headers)->postJson('/api/cv/guardar', [
            'cv_id' => $cvId,
            'pdf_base64' => $validPdf,
            'titulo_cv' => 'CV Editado',
            'perfil' => [
                'nombre' => 'Laura Gomez Editada',
                'email' => $this->estudiante->correo_institucional,
            ],
        ])->assertStatus(200);

        $this->assertDatabaseHas('historial_progreso', [
            'user_id' => $this->estudiante->id,
            'categoria' => 'cv',
            'titulo' => 'Actualización de cv',
            'accion_texto' => 'Ver perfil',
            'accion_url' => '/cv',
            'progreso' => 15,
        ]);
    }

    public function test_reportes_store_update_ramas_y_cambiar_estado_registran_historial_y_notificaciones(): void
    {
        $pngBase64 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

        $storeRes = $this->withHeaders($this->headers)->postJson('/api/reportes', [
            'area_pasantia' => 'Sistemas',
            'nombre_pasante' => 'Laura Gomez',
            'mes' => 'Abril',
            'fecha_inicio' => '2026-04-01',
            'fecha_fin' => '2026-04-30',
            'objetivo' => 'Objetivo Abril',
            'evidencias' => [$pngBase64],
            'actividades' => [
                ['actividad' => 'Act 1', 'fecha' => '2026-04-02', 'resultado_aprendizaje' => 'Res 1'],
            ],
        ]);
        $storeRes->assertStatus(201);
        $reporteId = $storeRes->json('data.id');

        $this->assertDatabaseHas('historial_progreso', [
            'user_id' => $this->estudiante->id,
            'categoria' => 'reportes',
            'titulo' => 'Creación de reporte',
            'accion_url' => "/reportes/{$reporteId}",
        ]);
        $this->assertDatabaseHas('historial_progreso', [
            'user_id' => $this->estudiante->id,
            'categoria' => 'reportes',
            'titulo' => 'Envío de reporte',
            'accion_url' => "/reportes/{$reporteId}",
        ]);
        $this->assertDatabaseHas('historial_progreso', [
            'user_id' => $this->estudiante->id,
            'categoria' => 'anexos',
            'titulo' => 'Anexo agregado al reporte',
            'accion_url' => "/reportes/{$reporteId}",
        ]);
        $this->assertDatabaseHas('notificaciones', [
            'user_id' => $this->estudiante->id,
            'titulo' => 'Reporte enviado',
            'tipo' => 'reporte',
            'enlace' => "/reportes/{$reporteId}",
        ]);

        // Rama solo actividad agregada (evidencias sin cambios -> sin evidencia nueva)
        $this->withHeaders($this->headers)->putJson("/api/reportes/{$reporteId}", [
            'area_pasantia' => 'Sistemas',
            'nombre_pasante' => 'Laura Gomez',
            'mes' => 'Abril',
            'fecha_inicio' => '2026-04-01',
            'fecha_fin' => '2026-04-30',
            'objetivo' => 'Objetivo Abril',
            'evidencias' => $storeRes->json('data.evidencias'),
            'actividades' => [
                ['actividad' => 'Act 1', 'fecha' => '2026-04-02', 'resultado_aprendizaje' => 'Res 1'],
                ['actividad' => 'Act 2', 'fecha' => '2026-04-03', 'resultado_aprendizaje' => 'Res 2'],
            ],
        ])->assertStatus(200);

        $this->assertDatabaseHas('notificaciones', [
            'user_id' => $this->estudiante->id,
            'titulo' => 'Nueva actividad en reporte',
            'enlace' => "/reportes/{$reporteId}",
        ]);

        // Rama solo evidencia agregada (actividades sin incrementar)
        $this->withHeaders($this->headers)->putJson("/api/reportes/{$reporteId}", [
            'area_pasantia' => 'Sistemas',
            'nombre_pasante' => 'Laura Gomez',
            'mes' => 'Abril',
            'fecha_inicio' => '2026-04-01',
            'fecha_fin' => '2026-04-30',
            'objetivo' => 'Objetivo Abril',
            'evidencias' => array_merge($storeRes->json('data.evidencias'), [$pngBase64]),
            'actividades' => [
                ['actividad' => 'Act 1', 'fecha' => '2026-04-02', 'resultado_aprendizaje' => 'Res 1'],
                ['actividad' => 'Act 2', 'fecha' => '2026-04-03', 'resultado_aprendizaje' => 'Res 2'],
            ],
        ])->assertStatus(200);

        $this->assertDatabaseHas('notificaciones', [
            'user_id' => $this->estudiante->id,
            'titulo' => 'Nueva imagen en reporte',
            'enlace' => "/reportes/{$reporteId}",
        ]);

        // Rama actualización general (sin nuevas actividades ni evidencias)
        $reporteActualizado = Reporte::findOrFail($reporteId);
        $this->withHeaders($this->headers)->putJson("/api/reportes/{$reporteId}", [
            'area_pasantia' => 'Sistemas',
            'nombre_pasante' => 'Laura Gomez',
            'mes' => 'Abril',
            'fecha_inicio' => '2026-04-01',
            'fecha_fin' => '2026-04-30',
            'objetivo' => 'Objetivo ajustado',
            'evidencias' => $reporteActualizado->evidencias,
            'actividades' => [
                ['actividad' => 'Act 1', 'fecha' => '2026-04-02', 'resultado_aprendizaje' => 'Res 1'],
                ['actividad' => 'Act 2', 'fecha' => '2026-04-03', 'resultado_aprendizaje' => 'Res 2'],
            ],
        ])->assertStatus(200);

        $this->assertDatabaseHas('historial_progreso', [
            'user_id' => $this->estudiante->id,
            'categoria' => 'reportes',
            'titulo' => 'Actualización de reporte',
            'accion_url' => "/reportes/{$reporteId}",
        ]);
        $this->assertDatabaseHas('notificaciones', [
            'user_id' => $this->estudiante->id,
            'titulo' => 'Reporte actualizado',
            'enlace' => "/reportes/{$reporteId}",
        ]);

        // Cambio de estado por supervisor
        $supervisor = User::create([
            'nombres' => 'Jenny',
            'apellidos' => 'Flores',
            'correo_institucional' => 'jenny.flores' . uniqid() . '@ugb.edu.sv',
            'password' => bcrypt('Secret123*'),
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);
        \App\Models\PersonalAdministrativo::create([
            'user_id' => $supervisor->id,
            'nombres' => 'Jenny',
            'apellidos' => 'Flores',
            'correo_institucional' => $supervisor->correo_institucional,
            'cargo' => 'supervisor',
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);
        $pasante = Pasante::updateOrCreate(
            ['user_id' => $this->estudiante->id],
            ['supervisor_id' => $supervisor->id, 'area' => 'Sistemas', 'tipo_pasantia' => 'interna', 'estado' => 'en_proceso']
        );
        AsignacionSupervision::updateOrCreate(
            ['pasante_id' => $pasante->id, 'estado' => 'activa'],
            ['supervisor_id' => $supervisor->id, 'fecha_asignacion' => now()]
        );
        $supHeaders = ['Authorization' => 'Bearer ' . JwtService::generarToken($supervisor)];

        $this->withHeaders($supHeaders)->patchJson("/api/reportes/{$reporteId}/estado", [
            'estado' => 'Observado',
        ])->assertStatus(200);

        $this->assertDatabaseHas('historial_progreso', [
            'user_id' => $this->estudiante->id,
            'categoria' => 'reportes_rechazados',
            'titulo' => 'Observaciones en reporte',
            'accion_url' => "/reportes/{$reporteId}",
        ]);
        $this->assertDatabaseHas('notificaciones', [
            'user_id' => $this->estudiante->id,
            'titulo' => 'Observaciones',
            'tipo' => 'observacion',
            'origen_tipo' => 'usuario',
            'remitente_nombre' => 'Jenny Flores',
            'enlace' => "/reportes/{$reporteId}",
        ]);
    }

    public function test_informe_final_store_y_cambiar_estado_y_pasantia_estado_registran_filas(): void
    {
        // Crear CV y reporte previos para disparar notificaciones de fases en pasantia
        $validPdf = 'data:application/pdf;base64,' . base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
        $this->withHeaders($this->headers)->postJson('/api/cv/guardar', [
            'pdf_base64' => $validPdf,
            'titulo_cv' => 'CV Fase',
            'perfil' => ['nombre' => 'Laura Gomez', 'email' => $this->estudiante->correo_institucional],
        ])->assertStatus(200);

        $reporte = Reporte::create([
            'user_id' => $this->estudiante->id,
            'area_pasantia' => 'Sistemas',
            'nombre_pasante' => 'Laura Gomez',
            'mes' => 'Mayo',
            'fecha_inicio' => '2026-05-01',
            'fecha_fin' => '2026-05-31',
            'objetivo' => 'Objetivo Mayo',
            'estado' => 'Aprobado',
            'evidencias' => [],
        ]);

        // PasantiaController::obtenerEstado -> verificarNotificacionesFases
        $this->withHeaders($this->headers)->getJson('/api/pasante/estado')->assertStatus(200);
        $this->assertDatabaseHas('notificaciones', [
            'user_id' => $this->estudiante->id,
            'titulo' => 'Fase 1 completada',
            'tipo' => 'sistema',
            'enlace' => '/cv',
        ]);
        $this->assertDatabaseHas('notificaciones', [
            'user_id' => $this->estudiante->id,
            'titulo' => 'Fase 2 completada',
            'tipo' => 'sistema',
            'enlace' => '/reportes',
        ]);

        // InformeFinalController::store
        $infRes = $this->withHeaders($this->headers)->postJson('/api/informes-finales', [
            'institucion' => 'Empresa Lote7',
            'presentacion' => 'Presentacion',
            'generalidades' => 'Generalidades',
            'procedimiento_pasantia' => 'Procedimiento',
            'descripcion_empresa' => 'Descripcion empresa',
            'descripcion_pasantia' => 'Descripcion pasantia',
            'estado' => 'Enviado',
            'reportes_ids' => [$reporte->id],
        ]);
        $infRes->assertStatus(201);
        $informeId = $infRes->json('data.id');

        $this->assertDatabaseHas('historial_progreso', [
            'user_id' => $this->estudiante->id,
            'categoria' => 'reportes',
            'titulo' => 'Envío de Informe Final',
            'accion_texto' => 'Ver informe final',
            'accion_url' => "/reportes/informe-final/{$informeId}",
            'progreso' => 100,
        ]);
        $this->assertDatabaseHas('notificaciones', [
            'user_id' => $this->estudiante->id,
            'titulo' => 'Informe final enviado',
            'tipo' => 'reporte',
            'enlace' => "/reportes/informe-final/{$informeId}",
        ]);

        // InformeFinalController::cambiarEstado por supervisor
        $supervisor = User::create([
            'nombres' => 'Carlos',
            'apellidos' => 'Supervisor',
            'correo_institucional' => 'carlos.sup' . uniqid() . '@ugb.edu.sv',
            'password' => bcrypt('Secret123*'),
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);
        \App\Models\PersonalAdministrativo::create([
            'user_id' => $supervisor->id,
            'nombres' => 'Carlos',
            'apellidos' => 'Supervisor',
            'correo_institucional' => $supervisor->correo_institucional,
            'cargo' => 'supervisor',
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);
        $pasante = Pasante::updateOrCreate(
            ['user_id' => $this->estudiante->id],
            ['supervisor_id' => $supervisor->id, 'area' => 'Sistemas', 'tipo_pasantia' => 'interna', 'estado' => 'en_proceso']
        );
        AsignacionSupervision::updateOrCreate(
            ['pasante_id' => $pasante->id, 'estado' => 'activa'],
            ['supervisor_id' => $supervisor->id, 'fecha_asignacion' => now()]
        );
        $supHeaders = ['Authorization' => 'Bearer ' . JwtService::generarToken($supervisor)];

        $this->withHeaders($supHeaders)->patchJson("/api/informes-finales/{$informeId}/estado", [
            'estado' => 'Observado',
            'observaciones' => 'Corregir presupuesto',
        ])->assertStatus(200);

        $this->assertDatabaseHas('notificaciones', [
            'user_id' => $this->estudiante->id,
            'titulo' => 'Observaciones en Informe Final',
            'tipo' => 'observacion',
            'origen_tipo' => 'usuario',
            'remitente_nombre' => 'Jenny Flores',
            'enlace' => "/reportes/informe-final/{$informeId}",
        ]);
        $this->assertDatabaseHas('historial_progreso', [
            'user_id' => $this->estudiante->id,
            'categoria' => 'reportes',
            'titulo' => 'Observaciones en Informe Final',
            'accion_url' => "/reportes/informe-final/{$informeId}",
            'progreso' => 100,
        ]);
    }
}
