<?php

namespace Tests\Feature;

use App\Models\AccesoExpediente;
use App\Models\AreaPasantia;
use App\Models\AsignacionSupervision;
use App\Models\CurriculumVitae;
use App\Models\Empresa;
use App\Models\Estudiante;
use App\Models\FotoPerfil;
use App\Models\HistorialProgreso;
use App\Models\InformeFinal;
use App\Models\Pasante;
use App\Models\PersonalAdministrativo;
use App\Models\Portafolio;
use App\Models\Reporte;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Fase3ExpedienteApiTest extends TestCase
{
    use RefreshDatabase;

    private function crearPersonal(
        string $correo,
        string $rol,
        string $nombres,
        string $apellidos,
        string $estadoUser = 'activo',
        string $estadoPersonal = 'activo'
    ): array {
        $user = User::create([
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => $rol,
            'estado' => $estadoUser,
        ]);

        PersonalAdministrativo::create([
            'user_id' => $user->id,
            'titulo' => 'Ing.',
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_institucional' => $correo,
            'cargo' => $rol === 'vice_decano' ? 'Vicedecano' : 'Supervisor',
            'rol' => $rol,
            'estado' => $estadoPersonal,
            'telefono' => '0000-0001',
            'direccion' => 'Campus Prueba',
            'facultad' => 'Facultad de Ciencia y Tecnología',
        ]);

        return [
            'user' => $user,
            'headers' => ['Authorization' => 'Bearer '.JwtService::generarToken($user)],
        ];
    }

    private function crearPasanteCompleto(int $supervisorId, int $asignadoPorId, ?int $supervisorAnteriorId = null): array
    {
        $areaUx = AreaPasantia::where('codigo', 'ux_ui')->firstOrFail();
        $empresa = Empresa::firstOrCreate(
            ['nombre_normalizado' => 'cass'],
            ['nombre' => 'CASS']
        );

        $est = Estudiante::create([
            'codigo_estudiante' => 'SMF301',
            'nombres' => 'Dallana Lucía',
            'apellidos' => 'Campos García',
            'genero' => 'F',
            'estado_civil' => 'Soltera',
            'dui' => '01234567-8',
            'direccion' => 'Usulután',
            'fecha_nacimiento' => '2000-05-20',
            'correo_secundario' => 'smf301@ugb.edu.sv',
            'telefono' => '2600-0000',
            'celular' => '7200-6452',
            'es_estudiante_activo' => false,
            'condicion' => 'egresado',
            'carrera' => 'Ingeniería en Sistemas y Redes Informáticas',
        ]);

        $userEst = User::create([
            'nombres' => 'Dallana Lucía',
            'apellidos' => 'Campos García',
            'correo_institucional' => 'smf301@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        $pasante = Pasante::create([
            'user_id' => $userEst->id,
            'estudiante_id' => $est->id,
            'supervisor_id' => $supervisorId,
            'empresa_id' => $empresa->id,
            'area_id' => $areaUx->id,
            'fecha_inicio_pasantia' => '2026-01-10',
            'area' => 'Ingeniería en Sistemas y Redes Informáticas',
            'tipo_pasantia' => 'interna',
            'estado' => 'en_proceso',
        ]);

        if ($supervisorAnteriorId !== null) {
            AsignacionSupervision::create([
                'pasante_id' => $pasante->id,
                'supervisor_id' => $supervisorAnteriorId,
                'asignado_por_id' => $asignadoPorId,
                'facultad' => 'Facultad de Ciencia y Tecnología',
                'estado' => 'reasignada',
                'fecha_asignacion' => '2026-01-05 09:00:00',
            ]);
        }

        AsignacionSupervision::create([
            'pasante_id' => $pasante->id,
            'supervisor_id' => $supervisorId,
            'asignado_por_id' => $asignadoPorId,
            'facultad' => 'Facultad de Ciencia y Tecnología',
            'estado' => 'activa',
            'fecha_asignacion' => '2026-03-01 09:00:00',
        ]);

        return [
            'user' => $userEst,
            'estudiante' => $est,
            'pasante' => $pasante,
            'headers' => ['Authorization' => 'Bearer '.JwtService::generarToken($userEst)],
        ];
    }

    private function pngValidoBytes(): string
    {
        return (string) base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+X2Z0AAAAASUVORK5CYII='
        );
    }

    private function pngValidoBase64(): string
    {
        return 'data:image/png;base64,'.base64_encode($this->pngValidoBytes());
    }

    public function test_expediente_devuelve_solo_diseno_fuentes_nuevas_sin_pii_y_historial_desde_reportes_e_informes(): void
    {
        $vice = $this->crearPersonal('vice.f3e@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $supDueno = $this->crearPersonal('sup1.f3e@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $ctx = $this->crearPasanteCompleto($supDueno['user']->id, $vice['user']->id);
        $pasante = $ctx['pasante'];
        $userEst = $ctx['user'];

        CurriculumVitae::create([
            'usuario_id' => $userEst->id,
            'titulo_cv' => 'CV Dallana',
            'profesion' => 'Ingeniería',
            'foto_url' => $this->pngValidoBase64(),
            'direccion' => 'Usulután Centro',
            'email' => 'smf301@ugb.edu.sv',
            'telefono' => '7200-6452',
            'sobre_mi' => 'Apasionada por la tecnología y ciberseguridad.',
            'educacion' => ['Egresada de Ingeniería en Sistemas'],
            'idiomas' => ['Español nativo', 'Inglés básico'],
            'conocimientos' => ['Protocolos IPv4/IPv6', 'Análisis de seguridad'],
            'valores' => ['Liderazgo', 'Responsabilidad'],
            'certificados' => ['CCNAv7: Introduction to Networks'],
            'logros' => ['Primer lugar Rally de Innovación 2023'],
            'estado' => 'activo',
        ]);

        Portafolio::create(['usuario_id' => $userEst->id, 'titulo' => 'GitHub', 'link_portafolio' => 'https://github.com/Dallana02-dev']);
        Portafolio::create(['usuario_id' => $userEst->id, 'titulo' => 'LinkedIn', 'link_portafolio' => 'https://www.linkedin.com/in/dallana-campos']);
        Portafolio::create(['usuario_id' => $userEst->id, 'titulo' => 'Portafolio web', 'link_portafolio' => 'dallana-portf.example.com']);
        Portafolio::create(['usuario_id' => $userEst->id, 'titulo' => 'XSS', 'link_portafolio' => 'javascript:alert(1)']);

        // Fila trampa en tabla historial_progreso: NO debe usarse ni aparecer en el expediente
        HistorialProgreso::create([
            'user_id' => $userEst->id,
            'categoria' => 'cv',
            'titulo' => 'Evento falso tabla historial_progreso',
            'fecha_exacta' => '2026-02-27 10:00:00',
            'progreso' => 99,
        ]);

        $rep1 = Reporte::create([
            'user_id' => $userEst->id,
            'pasante_id' => $pasante->id,
            'area_pasantia' => 'Redes',
            'nombre_pasante' => 'Dallana Campos',
            'mes' => 'Enero',
            'fecha_inicio' => '2026-01-01',
            'fecha_fin' => '2026-01-31',
            'objetivo' => 'Redes',
            'estado' => 'Aprobado',
        ]);
        $rep1->forceFill(['created_at' => '2026-01-20 08:45:45'])->save();

        $rep2 = Reporte::create([
            'user_id' => $userEst->id,
            'pasante_id' => $pasante->id,
            'area_pasantia' => 'Redes',
            'nombre_pasante' => 'Dallana Campos',
            'mes' => 'Febrero',
            'fecha_inicio' => '2026-02-01',
            'fecha_fin' => '2026-02-28',
            'objetivo' => 'Redes',
            'estado' => 'En revisión',
        ]);
        $rep2->forceFill(['created_at' => '2026-02-28 13:45:45'])->save();

        $inf = InformeFinal::create([
            'user_id' => $userEst->id,
            'pasante_id' => $pasante->id,
            'nombre_pasante' => 'Dallana Campos',
            'institucion' => 'Otra Vieja',
            'presentacion' => 'P',
            'generalidades' => 'G',
            'procedimiento_pasantia' => 'PP',
            'descripcion_empresa' => 'DE',
            'descripcion_pasantia' => 'DP',
            'estado' => 'Enviado',
        ]);
        $inf->forceFill(['created_at' => '2026-03-05 16:20:00'])->save();

        $res = $this->withHeaders($supDueno['headers'])
            ->getJson("/api/supervision/estudiantes/{$pasante->id}")
            ->assertStatus(200)
            ->assertJsonPath('data.pasante_id', $pasante->id)
            ->assertJsonPath('data.nombre', 'Dallana Lucía Campos García')
            ->assertJsonPath('data.subtitulo', 'Egresado(a) de Ingeniería en Sistemas y Redes Informáticas')
            ->assertJsonPath('data.supervisor', 'Juan Herrera')
            ->assertJsonPath('data.encargado', 'Juan Herrera')
            ->assertJsonPath('data.empresa', 'CASS')
            ->assertJsonPath('data.area', 'UX/UI')
            ->assertJsonPath('data.fecha_inicio', '2026-01-10')
            ->assertJsonPath('data.fase.codigo', 'fase_3')
            ->assertJsonPath('data.fase.etiqueta', 'Fase 3: Informe final')
            ->assertJsonPath('data.contacto.direccion', 'Usulután Centro')
            ->assertJsonPath('data.contacto.email', 'smf301@ugb.edu.sv')
            ->assertJsonPath('data.contacto.telefono', '7200-6452')
            ->assertJsonPath('data.cv.idiomas.0', 'Español nativo')
            ->assertJsonPath('data.portafolio.github', 'https://github.com/Dallana02-dev')
            ->assertJsonPath('data.portafolio.linkedin', 'https://www.linkedin.com/in/dallana-campos')
            ->assertJsonPath('data.portafolio.web', 'https://dallana-portf.example.com')
            ->assertJsonCount(3, 'data.portafolio.enlaces')
            ->assertJsonCount(3, 'data.historial_progreso')
            ->assertJsonPath('data.historial_progreso.0.eventos.0.tipo', 'informe_final')
            ->assertJsonPath('data.historial_progreso.0.eventos.0.estado', 'Enviado')
            ->assertJsonPath('data.historial_progreso.1.eventos.0.tipo', 'reporte')
            ->assertJsonPath('data.historial_progreso.1.eventos.0.estado', 'En revisión')
            ->assertJsonPath('data.historial_progreso.2.eventos.0.estado', 'Aprobado');

        // Solo diseño: no debe exponer listas crudas de reportes, informes_finales ni historial_asignaciones
        $data = $res->json('data');
        $this->assertArrayNotHasKey('reportes', $data);
        $this->assertArrayNotHasKey('informes_finales', $data);
        $this->assertArrayNotHasKey('historial_asignaciones', $data);

        // Ausencia total de datos sensibles y de fila trampa en tabla historial_progreso
        $jsonStr = (string) $res->getContent();
        $this->assertStringNotContainsString('Evento falso tabla historial_progreso', $jsonStr);
        $this->assertStringNotContainsString('data:image', $jsonStr);
        $this->assertStringNotContainsString('01234567-8', $jsonStr);
        $this->assertStringNotContainsString('2000-05-20', $jsonStr);
        $this->assertStringNotContainsString('javascript:alert', $jsonStr);

        // Vicedecano también puede consultar el expediente
        $this->withHeaders($vice['headers'])
            ->getJson("/api/supervision/estudiantes/{$pasante->id}")
            ->assertStatus(200);
    }

    public function test_autorizacion_404_unificado_para_ajeno_reasignado_inexistente_inactiva_y_estudiante(): void
    {
        $vice = $this->crearPersonal('vice.f3a@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $supDueno = $this->crearPersonal('sup1.f3a@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $supReasignado = $this->crearPersonal('sup.rea@ugb.edu.sv', 'supervisor', 'Carlos', 'Méndez');
        $supAjeno = $this->crearPersonal('sup.aje@ugb.edu.sv', 'supervisor', 'Marta', 'Flores');
        $supInactivo = $this->crearPersonal('sup.ina@ugb.edu.sv', 'supervisor', 'Pedro', 'Inactivo', 'inactivo', 'activo');

        $ctx = $this->crearPasanteCompleto($supDueno['user']->id, $vice['user']->id, $supReasignado['user']->id);
        $pasante = $ctx['pasante'];

        // ID inexistente o no numérico -> 404 con mensaje unificado
        $resInexistente = $this->withHeaders($supDueno['headers'])
            ->getJson('/api/supervision/estudiantes/999999')
            ->assertStatus(404);
        $resNoNumerico = $this->withHeaders($supDueno['headers'])
            ->getJson('/api/supervision/estudiantes/abc')
            ->assertStatus(404);

        // Supervisor ajeno y supervisor al que se le reasignó el pasante -> 404 con el MISMO mensaje
        $resAjeno = $this->withHeaders($supAjeno['headers'])
            ->getJson("/api/supervision/estudiantes/{$pasante->id}")
            ->assertStatus(404);
        $resReasignado = $this->withHeaders($supReasignado['headers'])
            ->getJson("/api/supervision/estudiantes/{$pasante->id}")
            ->assertStatus(404);

        $msgEsperado = 'Expediente no encontrado.';
        $this->assertSame($msgEsperado, $resInexistente->json('mensaje'));
        $this->assertSame($msgEsperado, $resNoNumerico->json('mensaje'));
        $this->assertSame($msgEsperado, $resAjeno->json('mensaje'));
        $this->assertSame($msgEsperado, $resReasignado->json('mensaje'));

        // Foto responde 404 unificado en los mismos casos (y cuando el pasante no tiene foto)
        $resFotoInex = $this->withHeaders($supDueno['headers'])->getJson('/api/supervision/estudiantes/999999/foto')->assertStatus(404);
        $resFotoNoNum = $this->withHeaders($supDueno['headers'])->getJson('/api/supervision/estudiantes/abc/foto')->assertStatus(404);
        $resFotoAjeno = $this->withHeaders($supAjeno['headers'])->getJson("/api/supervision/estudiantes/{$pasante->id}/foto")->assertStatus(404);
        $resFotoReasig = $this->withHeaders($supReasignado['headers'])->getJson("/api/supervision/estudiantes/{$pasante->id}/foto")->assertStatus(404);
        $resFotoVacia = $this->withHeaders($supDueno['headers'])->getJson("/api/supervision/estudiantes/{$pasante->id}/foto")->assertStatus(404);

        $msgFoto = 'Fotografía no encontrada.';
        $this->assertSame($msgFoto, $resFotoInex->json('mensaje'));
        $this->assertSame($msgFoto, $resFotoNoNum->json('mensaje'));
        $this->assertSame($msgFoto, $resFotoAjeno->json('mensaje'));
        $this->assertSame($msgFoto, $resFotoReasig->json('mensaje'));
        $this->assertSame($msgFoto, $resFotoVacia->json('mensaje'));

        // Estudiante y cuenta inactiva -> 403 antes de revelar existencia
        $this->withHeaders($ctx['headers'])->getJson("/api/supervision/estudiantes/{$pasante->id}")->assertStatus(403);
        $this->withHeaders($ctx['headers'])->getJson("/api/supervision/estudiantes/{$pasante->id}/foto")->assertStatus(403);
        $this->withHeaders($supInactivo['headers'])->getJson("/api/supervision/estudiantes/{$pasante->id}")->assertStatus(403);
    }

    public function test_registro_accesos_maximo_uno_cada_5_min_y_no_registra_304(): void
    {
        $vice = $this->crearPersonal('vice.acc@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $supDueno = $this->crearPersonal('sup.acc@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $ctx = $this->crearPasanteCompleto($supDueno['user']->id, $vice['user']->id);
        $pasante = $ctx['pasante'];

        // 1. Respuesta 304 con If-None-Match NO registra acceso (primero obtenemos el ETag sin usuario extra consultando como vicedecano? No: primero abre el supervisor y luego 304 del vicedecano no registra nada)
        // 10 consultas seguidas 200 (incluyendo parámetros manipulados como ?auto=1) dejan UN solo registro para supDueno
        $etag = null;
        for ($i = 0; $i < 10; $i++) {
            $url = $i === 0
                ? "/api/supervision/estudiantes/{$pasante->id}?auto=1"
                : "/api/supervision/estudiantes/{$pasante->id}";

            $res = $this->withHeaders($supDueno['headers'])
                ->getJson($url)
                ->assertStatus(200);
            $etag = $res->headers->get('ETag');
        }

        $this->assertNotEmpty($etag);
        $this->assertEquals(
            1,
            AccesoExpediente::where('user_id', $supDueno['user']->id)
                ->where('pasante_id', $pasante->id)
                ->count()
        );

        // 2. Respuesta 304 (con If-None-Match) NO registra acceso para otro usuario
        $this->withHeaders(array_merge($vice['headers'], ['If-None-Match' => $etag]))
            ->getJson("/api/supervision/estudiantes/{$pasante->id}")
            ->assertStatus(304);

        $this->assertEquals(
            0,
            AccesoExpediente::where('user_id', $vice['user']->id)
                ->where('pasante_id', $pasante->id)
                ->count()
        );

        // 3. Transcurridos más de 5 minutos, una nueva apertura 200 vuelve a registrar acceso
        $this->flushHeaders();
        AccesoExpediente::where('user_id', $supDueno['user']->id)
            ->where('pasante_id', $pasante->id)
            ->update(['created_at' => now()->subMinutes(6)]);

        $this->withHeaders($supDueno['headers'])
            ->getJson("/api/supervision/estudiantes/{$pasante->id}")
            ->assertStatus(200);

        $this->assertEquals(
            2,
            AccesoExpediente::where('user_id', $supDueno['user']->id)
                ->where('pasante_id', $pasante->id)
                ->count()
        );
    }

    public function test_foto_desde_fotos_perfil_base64_y_ruta_con_validaciones_de_seguridad(): void
    {
        $vice = $this->crearPersonal('vice.f3f@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $supDueno = $this->crearPersonal('sup1.f3f@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $ctx = $this->crearPasanteCompleto($supDueno['user']->id, $vice['user']->id);
        $pasante = $ctx['pasante'];
        $userEst = $ctx['user'];

        // A. Foto desde base64 válido (<= 2 MB) y ETag + 304
        $cv = CurriculumVitae::create([
            'usuario_id' => $userEst->id,
            'titulo_cv' => 'CV PNG',
            'nombre_completo' => 'Dallana Lucía Campos García',
            'foto_url' => $this->pngValidoBase64(),
            'estado' => 'activo',
        ]);

        $resB64 = $this->withHeaders($supDueno['headers'])
            ->get("/api/supervision/estudiantes/{$pasante->id}/foto")
            ->assertStatus(200)
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertStringContainsString('max-age=86400', strtolower((string) $resB64->headers->get('Cache-Control')));
        $this->withHeaders(array_merge($supDueno['headers'], ['If-None-Match' => $resB64->headers->get('ETag')]))
            ->get("/api/supervision/estudiantes/{$pasante->id}/foto")
            ->assertStatus(304);

        $this->flushHeaders();

        // B. Base64 > 2 MB y SVG rechazados (404)
        $bytesGrandes = str_repeat('A', 2100000);
        $cv->update(['foto_url' => 'data:image/png;base64,'.base64_encode($bytesGrandes)]);
        $this->withHeaders($supDueno['headers'])->get("/api/supervision/estudiantes/{$pasante->id}/foto")->assertStatus(404);

        $cv->update(['foto_url' => 'data:image/svg+xml;base64,'.base64_encode('<svg onload="alert(1)"></svg>')]);
        $this->withHeaders($supDueno['headers'])->get("/api/supervision/estudiantes/{$pasante->id}/foto")->assertStatus(404);

        // C. Foto desde ruta válida via SafeFileResolver (/api/storage/cv_fotos/...) y rechazo de rutas peligrosas
        $relDir = 'cv_fotos/test_f3_'.uniqid();
        $absDir = storage_path('app/public/'.$relDir);
        if (! File::isDirectory($absDir)) {
            $this->assertTrue(File::makeDirectory($absDir, 0775, true, true));
        }
        $absFile = $absDir.DIRECTORY_SEPARATOR.'avatar.png';
        $this->assertNotFalse(File::put($absFile, $this->pngValidoBytes()));

        $symlinkDir = null;
        try {
            $cv->update(['foto_url' => '/api/storage/'.$relDir.'/avatar.png']);
            $this->withHeaders($supDueno['headers'])
                ->get("/api/supervision/estudiantes/{$pasante->id}/foto")
                ->assertStatus(200)
                ->assertHeader('Content-Type', 'image/png');

            // Rutas peligrosas rechazadas con 404
            foreach ([
                '/api/storage/cv_fotos/../../.env',
                '/api/storage/../private/algo.png',
                'https://evil.example.com/avatar.png',
                'C:\\Windows\\System32\\drivers\\etc\\hosts',
                '/etc/passwd',
                '/api/storage/informes/otro_directorio.png',
                '/api/storage/'.$relDir.'/xss.svg',
            ] as $rutaInsegura) {
                $cv->update(['foto_url' => $rutaInsegura]);
                $this->withHeaders($supDueno['headers'])
                    ->get("/api/supervision/estudiantes/{$pasante->id}/foto")
                    ->assertStatus(404);
            }

            // Enlace simbólico si el sistema operativo permite crearlo sin elevación
            $linkPath = $absDir.DIRECTORY_SEPARATOR.'link_avatar.png';
            $enlaceCreado = false;
            $prevHandler = set_error_handler(
                static fn (int $severity, string $message): bool => ($severity & error_reporting()) !== 0 || $message === ''
            );
            try {
                $enlaceCreado = symlink($absFile, $linkPath);
            } finally {
                if (restore_error_handler() === false && $prevHandler !== null) {
                    $this->fail('No se pudo restaurar el manejador de errores tras symlink.');
                }
            }
            if ($enlaceCreado) {
                $symlinkDir = $linkPath;
                $cv->update(['foto_url' => '/api/storage/'.$relDir.'/link_avatar.png']);
                $this->withHeaders($supDueno['headers'])
                    ->get("/api/supervision/estudiantes/{$pasante->id}/foto")
                    ->assertStatus(404);
            }
        } finally {
            if ($symlinkDir !== null && (is_link($symlinkDir) || File::isFile($symlinkDir))) {
                $this->assertTrue(File::delete($symlinkDir));
            }
            if (File::isDirectory($absDir)) {
                $this->assertTrue(File::deleteDirectory($absDir));
            }
        }

        // D. Foto real almacenada en tabla fotos_perfil (prioritaria sobre CV)
        $gdImg = imagecreatetruecolor(8, 8);
        ob_start();
        imagewebp($gdImg, null, 80);
        $webpBytes = (string) ob_get_clean();
        imagedestroy($gdImg);
        $hashWebp = hash('sha256', $webpBytes);

        FotoPerfil::guardarParaUsuario($userEst->id, 'image/webp', $webpBytes, 8, 8, $hashWebp);

        $this->flushHeaders();
        $resPg = $this->withHeaders($vice['headers'])
            ->get("/api/supervision/estudiantes/{$pasante->id}/foto")
            ->assertStatus(200)
            ->assertHeader('Content-Type', 'image/webp')
            ->assertHeader('ETag', '"'.$hashWebp.'"');

        $this->withHeaders(array_merge($supDueno['headers'], ['If-None-Match' => $resPg->headers->get('ETag')]))
            ->get("/api/supervision/estudiantes/{$pasante->id}/foto")
            ->assertStatus(304);
    }
}
