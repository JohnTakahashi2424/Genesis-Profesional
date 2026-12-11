<?php

namespace Tests\Feature;

use App\Http\Controllers\CvController;
use App\Http\Controllers\HistorialProgresoController;
use App\Http\Controllers\InformeFinalController;
use App\Http\Controllers\NotificacionController;
use App\Http\Controllers\PasantiaController;
use App\Http\Controllers\PortafolioController;
use App\Http\Controllers\ReporteController;
use App\Models\AsignacionSupervision;
use App\Models\CodigoRecuperacion;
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
use App\Services\CvStorageService;
use App\Services\JwtService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Lote8CharacterizationTest extends TestCase
{
    private User $estudiante;

    private User $supervisor;

    private array $headers;

    private array $supHeaders;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Mail::fake();
        Http::fake([
            'https://api.brevo.com/*' => Http::response(['messageId' => 'mock-brevo-id'], 201),
        ]);
        $this->artisan('migrate');

        $correoEst = 'ana.mejia'.bin2hex(random_bytes(4)).'@ugb.edu.sv';
        Estudiante::create([
            'codigo_estudiante' => explode('@', $correoEst)[0],
            'nombres' => 'Ana',
            'apellidos' => 'Mejia',
            'correo_principal' => $correoEst,
            'correo_secundario' => $correoEst,
            'es_estudiante_activo' => true,
        ]);

        $this->estudiante = User::create([
            'nombres' => 'Ana',
            'apellidos' => 'Mejia',
            'correo_institucional' => $correoEst,
            'password' => bcrypt('Secret123*'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        $correoSup = 'luis.sup'.bin2hex(random_bytes(4)).'@ugb.edu.sv';
        $this->supervisor = User::create([
            'nombres' => 'Luis',
            'apellidos' => 'Supervisor',
            'correo_institucional' => $correoSup,
            'password' => bcrypt('Secret123*'),
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);
        PersonalAdministrativo::create([
            'user_id' => $this->supervisor->id,
            'nombres' => 'Luis',
            'apellidos' => 'Supervisor',
            'correo_institucional' => $correoSup,
            'cargo' => 'supervisor',
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);

        $this->headers = ['Authorization' => 'Bearer '.JwtService::generarToken($this->estudiante)];
        $this->supHeaders = ['Authorization' => 'Bearer '.JwtService::generarToken($this->supervisor)];
    }

    public function test_historial_progreso_atributos_de_fecha_manejan_nulo_y_fecha_valida(): void
    {
        $sinFecha = new HistorialProgreso;
        $this->assertSame('', $sinFecha->fecha_agrupada);
        $this->assertSame('', $sinFecha->fecha_hora_formateada);

        $conFecha = new HistorialProgreso(['fecha_exacta' => '2026-04-15 14:30:00']);
        $this->assertNotSame('', $conFecha->fecha_agrupada);
        $this->assertStringContainsString('-', $conFecha->fecha_hora_formateada);
    }

    public function test_cv_storage_service_sincronizar_foto_usuario_cubre_existente_e_inexistente(): void
    {
        $service = new CvStorageService;
        $intentosGuardado = [];

        User::saving(function (User $u) use (&$intentosGuardado) {
            $intentosGuardado[] = $u->id;

            return false; // Cancelar guardado antes de tocar columnas opcionales en SQLite
        });

        $service->sincronizarFotoUsuario($this->estudiante->id, '/api/storage/cv_fotos/1/foto.png');
        $service->sincronizarFotoUsuario(999999, '/api/storage/cv_fotos/999999/foto.png');

        $this->assertSame([$this->estudiante->id], $intentosGuardado);
    }

    public function test_jwt_middleware_rechaza_bearer_vacio_y_token_invalido(): void
    {
        $this->getJson('/api/notificaciones/contador')
            ->assertStatus(401)
            ->assertJsonPath('mensaje', 'Token de sesión no proporcionado. Por favor, inicie sesión.');

        $this->withHeaders(['Authorization' => 'Bearer '])
            ->getJson('/api/notificaciones/contador')
            ->assertStatus(401)
            ->assertJsonPath('mensaje', 'Token de sesión no proporcionado. Por favor, inicie sesión.');

        $this->withHeaders(['Authorization' => 'Bearer 0'])
            ->getJson('/api/notificaciones/contador')
            ->assertStatus(401)
            ->assertJsonPath('mensaje', 'Token de sesión no proporcionado. Por favor, inicie sesión.');

        $this->withHeaders(['Authorization' => 'Bearer token.invalido.xyz'])
            ->getJson('/api/notificaciones/contador')
            ->assertStatus(401)
            ->assertJsonPath('mensaje', 'Token de sesión inválido o ha expirado. Por favor, inicie sesión nuevamente.');
    }

    public function test_controladores_rechazan_user_id_nulo_cuando_falta_atributo_jwt(): void
    {
        $reqSinJwt = Request::create('/api/test', 'GET');

        $this->assertSame(401, app(HistorialProgresoController::class)->index($reqSinJwt)->getStatusCode());
        $this->assertSame(401, app(PasantiaController::class)->obtenerEstado($reqSinJwt)->getStatusCode());
        $this->assertSame(401, app(PortafolioController::class)->index($reqSinJwt)->getStatusCode());
        $this->assertSame(401, app(CvController::class)->obtener($reqSinJwt, 1)->getStatusCode());
        $this->assertSame(401, app(InformeFinalController::class)->index($reqSinJwt)->getStatusCode());
        $this->assertSame(401, app(ReporteController::class)->index($reqSinJwt)->getStatusCode());
        $this->assertSame(401, app(NotificacionController::class)->contador($reqSinJwt)->getStatusCode());
    }

    public function test_recuperacion_password_ramas_usuario_y_codigo_invalido_o_inexistente(): void
    {
        $noExiste = 'noexiste'.bin2hex(random_bytes(4)).'@ugb.edu.sv';

        $this->postJson('/api/auth/verificar-correo-recuperacion', ['correo' => $noExiste])
            ->assertStatus(404)
            ->assertJsonPath('existe', false);

        $this->postJson('/api/auth/verificar-correo-recuperacion', ['correo' => $this->estudiante->correo_institucional])
            ->assertStatus(200)
            ->assertJsonPath('existe', true);

        $this->postJson('/api/auth/enviar-codigo', ['correo' => $noExiste])
            ->assertStatus(404);

        $this->postJson('/api/auth/verificar-codigo', [
            'correo' => $this->estudiante->correo_institucional,
            'codigo' => '123456',
        ])->assertStatus(422);

        $codigo = CodigoRecuperacion::generarParaCorreo($this->estudiante->correo_institucional);

        $this->postJson('/api/auth/verificar-codigo', [
            'correo' => $this->estudiante->correo_institucional,
            'codigo' => '000000',
        ])->assertStatus(422);

        $codigoHuerfano = CodigoRecuperacion::generarParaCorreo($noExiste);
        $this->postJson('/api/auth/recuperar', [
            'correo' => $noExiste,
            'codigo' => '999999',
            'contrasena' => 'ClaveSegura123*',
            'contrasena_confirmation' => 'ClaveSegura123*',
        ])->assertStatus(422);

        $this->postJson('/api/auth/recuperar', [
            'correo' => $noExiste,
            'codigo' => $codigoHuerfano['codigo_plano'],
            'contrasena' => 'ClaveSegura123*',
            'contrasena_confirmation' => 'ClaveSegura123*',
        ])->assertStatus(404);

        $this->assertNotNull($codigo);
    }

    public function test_historial_progreso_controller_sincroniza_informes_filtra_y_maneja_404(): void
    {
        $this->withHeaders($this->headers)
            ->getJson('/api/historial-progreso?categoria=invalida')
            ->assertStatus(422);

        InformeFinal::create([
            'user_id' => $this->estudiante->id,
            'nombre_pasante' => 'Ana Mejia',
            'institucion' => 'UGB',
            'presentacion' => 'P',
            'generalidades' => 'G',
            'procedimiento_pasantia' => 'PP',
            'descripcion_empresa' => 'DE',
            'descripcion_pasantia' => 'DP',
            'estado' => 'Enviado',
        ]);

        // Primera lectura sincroniza el informe final al historial (!$existe -> $huboNuevos)
        $this->withHeaders($this->headers)
            ->getJson('/api/historial-progreso')
            ->assertStatus(200)
            ->assertJsonPath('exito', true)
            ->assertJsonPath('total', 1);

        // Segunda lectura con filtro por categoria no duplica ($existe !== null)
        $this->withHeaders($this->headers)
            ->getJson('/api/historial-progreso?categoria=reportes&limit=5')
            ->assertStatus(200)
            ->assertJsonPath('total', 1);

        $this->withHeaders($this->headers)
            ->deleteJson('/api/historial-progreso/999999')
            ->assertStatus(404);
    }

    public function test_pasantia_controller_maneja_usuario_inexistente_y_relectura_de_fases(): void
    {
        $correoVice = 'vicedecano.'.bin2hex(random_bytes(4)).'@ugb.edu.sv';
        $vicedecano = User::create([
            'nombres' => 'Vicedecano',
            'apellidos' => 'Global',
            'correo_institucional' => $correoVice,
            'password' => bcrypt('Secret123*'),
            'rol' => 'vice_decano',
            'estado' => 'activo',
        ]);
        PersonalAdministrativo::create([
            'user_id' => $vicedecano->id,
            'nombres' => 'Vicedecano',
            'apellidos' => 'Global',
            'correo_institucional' => $correoVice,
            'cargo' => 'vice_decano',
            'rol' => 'vice_decano',
            'estado' => 'activo',
        ]);
        $viceHeaders = ['Authorization' => 'Bearer '.JwtService::generarToken($vicedecano)];

        $this->withHeaders($viceHeaders)
            ->getJson('/api/pasante/estado?user_id=999999')
            ->assertStatus(404);

        $this->withHeaders($viceHeaders)
            ->getJson('/api/pasante/estado?correo=fantasma'.bin2hex(random_bytes(4)).'@ugb.edu.sv')
            ->assertStatus(404);

        // Primera consulta crea Pasante; segunda consulta conserva cálculo unificado (Fase 1: Inicio)
        $this->withHeaders($this->headers)
            ->getJson('/api/pasante/estado')
            ->assertStatus(200)
            ->assertJsonPath('pasantia.fase_actual', 'Fase 1: Inicio');

        $resPasante = $this->withHeaders($this->headers)
            ->getJson('/api/pasante/estado')
            ->assertStatus(200)
            ->assertJsonPath('pasantia.fase_actual', 'Fase 1: Inicio');

        $pasanteId = (int) $resPasante->json('pasantia.id');

        // Completar CV + Reporte + InformeFinal vinculados al pasante (Fase 3: Informe final) y luego finalizar (Fase 4: Finalizado)
        CurriculumVitae::create(['usuario_id' => $this->estudiante->id, 'titulo_cv' => 'CV F3', 'estado' => 'activo']);
        Reporte::create([
            'pasante_id' => $pasanteId,
            'user_id' => $this->estudiante->id,
            'area_pasantia' => 'Sistemas',
            'nombre_pasante' => 'Ana Mejia',
            'mes' => 'Mayo',
            'fecha_inicio' => '2026-05-01',
            'fecha_fin' => '2026-05-31',
            'objetivo' => 'Obj',
            'estado' => 'Aprobado',
            'evidencias' => [],
        ]);
        InformeFinal::create([
            'pasante_id' => $pasanteId,
            'user_id' => $this->estudiante->id,
            'nombre_pasante' => 'Ana Mejia',
            'institucion' => 'UGB',
            'presentacion' => 'P',
            'generalidades' => 'G',
            'procedimiento_pasantia' => 'PP',
            'descripcion_empresa' => 'DE',
            'descripcion_pasantia' => 'DP',
            'estado' => 'Enviado',
        ]);

        $this->withHeaders($this->headers)
            ->getJson('/api/pasante/estado')
            ->assertStatus(200)
            ->assertJsonPath('pasantia.fase_actual', 'Fase 3: Informe final');

        Pasante::whereKey($pasanteId)->update(['estado' => 'completada']);

        $this->withHeaders($this->headers)
            ->getJson('/api/pasante/estado')
            ->assertStatus(200)
            ->assertJsonPath('pasantia.fase_actual', 'Fase 4: Finalizado');

        $this->assertSame(1, Notificacion::where('user_id', $this->estudiante->id)->where('titulo', 'Fase 3 completada')->count());
    }

    public function test_portafolio_controller_ramas_vacio_404_y_guardar_crear_actualizar(): void
    {
        $this->withHeaders($this->headers)
            ->getJson("/api/portafolio/obtener/{$this->estudiante->id}")
            ->assertStatus(200)
            ->assertJsonPath('link_portafolio', null)
            ->assertJsonCount(0, 'data');

        $this->withHeaders($this->headers)
            ->putJson('/api/portafolio/999999', [
                'titulo' => 'No existe',
                'link' => 'https://example.com',
            ])->assertStatus(404);

        $this->withHeaders($this->headers)
            ->deleteJson('/api/portafolio/999999')
            ->assertStatus(404);

        $this->withHeaders($this->headers)
            ->postJson('/api/portafolio/guardar', ['link_portafolio' => 'github.com/ana'])
            ->assertStatus(200);

        $this->withHeaders($this->headers)
            ->postJson('/api/portafolio/guardar', ['link_portafolio' => 'gitlab.com/ana'])
            ->assertStatus(200);

        $this->assertSame(1, Portafolio::where('usuario_id', $this->estudiante->id)->count());
    }

    public function test_auth_controller_cubre_ramas_login_verificar_correo_y_registro(): void
    {
        $this->postJson('/api/auth/login', [
            'correo' => 'noexiste'.bin2hex(random_bytes(4)).'@ugb.edu.sv',
            'contrasena' => 'Secret123*',
        ])->assertStatus(404);

        // Ya registrado
        $this->postJson('/api/auth/verificar-correo', [
            'correo' => $this->estudiante->correo_institucional,
        ])->assertStatus(422);

        // No en padron
        $fueraPadron = 'fuerapadron'.bin2hex(random_bytes(4)).'@ugb.edu.sv';
        $this->postJson('/api/auth/verificar-correo', ['correo' => $fueraPadron])
            ->assertStatus(422);
        $this->postJson('/api/auth/registro', [
            'nombres' => 'Xavier',
            'apellidos' => 'Yanez',
            'correo' => $fueraPadron,
            'contrasena' => 'Secret123*',
        ])->assertStatus(400);

        // Estudiante inactivo
        $codInactivo = 'usss'.random_int(100000, 999999);
        $correoInactivo = $codInactivo.'@ugb.edu.sv';
        Estudiante::create([
            'codigo_estudiante' => $codInactivo,
            'nombres' => 'Inactivo',
            'apellidos' => 'Test',
            'correo_principal' => $correoInactivo,
            'correo_secundario' => $correoInactivo,
            'es_estudiante_activo' => false,
        ]);

        $this->postJson('/api/auth/verificar-correo', ['correo' => $correoInactivo])
            ->assertStatus(422);
        $this->postJson('/api/auth/registro', [
            'nombres' => 'Inactivo',
            'apellidos' => 'Test',
            'correo' => $correoInactivo,
            'contrasena' => 'Secret123*',
        ])->assertStatus(403);

        // Personal administrativo disponible y registro exitoso
        $correoPersonal = 'personal'.bin2hex(random_bytes(4)).'@ugb.edu.sv';
        DB::table('personal_administrativo')->insert([
            'nombres' => 'Pedro',
            'apellidos' => 'Coord',
            'correo_institucional' => $correoPersonal,
            'password' => bcrypt('Secret123*'),
            'cargo' => 'supervisor',
        ]);

        $this->postJson('/api/auth/verificar-correo', ['correo' => $correoPersonal])
            ->assertStatus(200)
            ->assertJsonPath('disponible', true);

        $this->postJson('/api/auth/registro', [
            'nombres' => 'Pedro',
            'apellidos' => 'Coord',
            'correo' => $correoPersonal,
            'contrasena' => 'Secret123*',
        ])->assertStatus(201)->assertJsonPath('usuario.rol', 'supervisor');
    }

    public function test_cv_controller_ramas_obtener_vacio_cv_id_vacio_y_404(): void
    {
        $this->withHeaders($this->headers)
            ->getJson("/api/cv/obtener/{$this->estudiante->id}")
            ->assertStatus(200)
            ->assertJsonPath('tiene_cv', false);

        $validPdf = 'data:application/pdf;base64,'.base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");
        $res = $this->withHeaders($this->headers)->postJson('/api/cv/guardar', [
            'cv_id' => '',
            'pdf_base64' => $validPdf,
            'titulo_cv' => 'CV Lote8',
            'perfil' => ['nombre' => 'Ana Mejia', 'email' => $this->estudiante->correo_institucional],
        ])->assertStatus(200);

        $cvId = $res->json('cv_id');
        $this->assertNotNull($cvId);

        // cv_id en 0 y '0' debe tratarse igual que vacio (!empty($cvId) === false)
        $this->withHeaders($this->headers)->postJson('/api/cv/guardar', [
            'cv_id' => 0,
            'pdf_base64' => $validPdf,
            'titulo_cv' => 'CV Lote8 ZeroInt',
            'perfil' => ['nombre' => 'Ana Mejia', 'email' => $this->estudiante->correo_institucional],
        ])->assertStatus(200)->assertJsonPath('cv_id', $cvId);

        $this->withHeaders($this->headers)->postJson('/api/cv/guardar', [
            'cv_id' => '0',
            'pdf_base64' => $validPdf,
            'titulo_cv' => 'CV Lote8 ZeroStr',
            'perfil' => ['nombre' => 'Ana Mejia', 'email' => $this->estudiante->correo_institucional],
        ])->assertStatus(200)->assertJsonPath('cv_id', $cvId);

        // Actualizacion con cv_id explicito cuando ya existe
        $this->withHeaders($this->headers)->postJson('/api/cv/guardar', [
            'cv_id' => $cvId,
            'pdf_base64' => $validPdf,
            'titulo_cv' => 'CV Lote8 Editado',
            'perfil' => ['nombre' => 'Ana Mejia', 'email' => $this->estudiante->correo_institucional],
        ])->assertStatus(200);

        $this->assertSame(1, CurriculumVitae::where('usuario_id', $this->estudiante->id)->count());

        $this->withHeaders($this->headers)
            ->deleteJson('/api/cv/eliminar/999999')
            ->assertStatus(404);
    }

    public function test_informe_final_controller_formulario_inicial_nombre_vacio_y_404(): void
    {
        Reporte::create([
            'user_id' => $this->estudiante->id,
            'area_pasantia' => 'Sistemas',
            'nombre_pasante' => 'Ana Mejia',
            'mes' => 'Febrero',
            'fecha_inicio' => '2026-02-01',
            'fecha_fin' => '2026-02-28',
            'objetivo' => 'Obj',
            'estado' => 'Aprobado',
            'evidencias' => [],
        ]);

        $this->withHeaders($this->headers)
            ->getJson('/api/informes-finales/formulario-inicial')
            ->assertStatus(200)
            ->assertJsonPath('exito', true)
            ->assertJsonPath('data.reportes_disponibles.0.mes', 'Febrero');

        // Fallback por campo mes cuando fecha_inicio es nula en calcularScorePeriodoReporte
        $ctrl = new InformeFinalController;
        $rm = new \ReflectionMethod($ctrl, 'calcularScorePeriodoReporte');
        $score = $rm->invoke($ctrl, (object) ['fecha_inicio' => null, 'mes' => 'Febrero', 'periodo' => ''], ['febrero' => 2]);
        $this->assertSame(202602, $score);

        // Store con nombre_pasante vacio ('') debe resolver nombre desde User
        $storeRes = $this->withHeaders($this->headers)->postJson('/api/informes-finales', [
            'nombre_pasante' => '',
            'institucion' => 'UGB',
            'presentacion' => 'P',
            'generalidades' => 'G',
            'procedimiento_pasantia' => 'PP',
            'descripcion_empresa' => 'DE',
            'descripcion_pasantia' => 'DP',
        ])->assertStatus(201);
        $this->assertSame('Ana Mejia', $storeRes->json('data.nombre_pasante'));

        $this->withHeaders($this->headers)->getJson('/api/informes-finales/999999')->assertStatus(404);
        $this->withHeaders($this->headers)->putJson('/api/informes-finales/999999', ['institucion' => 'X'])->assertStatus(404);
        $this->withHeaders($this->headers)->deleteJson('/api/informes-finales/999999')->assertStatus(404);
        $this->withHeaders($this->supHeaders)->patchJson('/api/informes-finales/999999/estado', ['estado' => 'Aprobado'])->assertStatus(404);
    }

    public function test_reporte_controller_formulario_filtros_pasante_y_404(): void
    {
        $pasante = Pasante::create([
            'user_id' => $this->estudiante->id,
            'supervisor_id' => $this->supervisor->id,
            'area' => 'Desarrollo Web',
            'tipo_pasantia' => 'interna',
            'estado' => 'en_proceso',
        ]);
        AsignacionSupervision::create([
            'pasante_id' => $pasante->id,
            'supervisor_id' => $this->supervisor->id,
            'estado' => 'activa',
            'fecha_asignacion' => now(),
        ]);

        $this->withHeaders($this->headers)
            ->getJson('/api/reportes/formulario-inicial')
            ->assertStatus(200)
            ->assertJsonPath('data.pasante_id', $pasante->id)
            ->assertJsonPath('data.area_pasantia', 'Desarrollo Web');

        Reporte::create([
            'user_id' => $this->estudiante->id,
            'pasante_id' => $pasante->id,
            'area_pasantia' => 'Desarrollo Web',
            'nombre_pasante' => 'Ana Mejia',
            'mes' => 'Abril',
            'fecha_inicio' => '2026-04-01',
            'fecha_fin' => '2026-04-30',
            'objetivo' => 'Obj',
            'estado' => 'Enviado',
            'evidencias' => [],
        ]);

        // Privilegiado filtrando por pasante_id sin user_id (userIdFiltro = null / '')
        $this->withHeaders($this->supHeaders)
            ->getJson("/api/reportes?pasante_id={$pasante->id}")
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->withHeaders($this->headers)->getJson('/api/reportes/999999')->assertStatus(404);
        $this->withHeaders($this->headers)->putJson('/api/reportes/999999', [])->assertStatus(404);
        $this->withHeaders($this->headers)->deleteJson('/api/reportes/999999')->assertStatus(404);
        $this->withHeaders($this->supHeaders)->patchJson('/api/reportes/999999/estado', ['estado' => 'Aprobado'])->assertStatus(404);
    }

    public function test_notificacion_controller_marcar_todas_leidas_y_404(): void
    {
        Notificacion::create([
            'user_id' => $this->estudiante->id,
            'titulo' => 'N1',
            'mensaje' => 'M1',
            'tipo' => 'general',
        ]);

        $this->withHeaders($this->headers)
            ->postJson('/api/notificaciones/marcar-todas-leidas')
            ->assertStatus(200)
            ->assertJsonPath('no_leidas_count', 0);

        $this->withHeaders($this->headers)->patchJson('/api/notificaciones/999999/leer')->assertStatus(404);
        $this->withHeaders($this->headers)->deleteJson('/api/notificaciones/999999')->assertStatus(404);
    }
}
