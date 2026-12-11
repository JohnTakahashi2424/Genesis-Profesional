<?php

namespace Tests\Feature;

use App\Mail\CodigoRecuperacionMail;
use App\Models\CodigoRecuperacion;
use App\Models\Estudiante;
use App\Models\Notificacion;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SmokeCriticalFlowsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Mail::fake();
        Http::fake([
            'https://api.brevo.com/*' => Http::response(['messageId' => 'mock-brevo-id'], 201),
        ]);
        $this->artisan('migrate');
    }

    public function test_flujos_criticos_end_to_end_simulados(): void
    {
        $correo = 'smoke.tester' . uniqid() . '@ugb.edu.sv';
        Estudiante::create([
            'codigo_estudiante' => explode('@', $correo)[0],
            'nombres' => 'Smoke',
            'apellidos' => 'Tester',
            'correo_principal' => $correo,
            'correo_secundario' => $correo,
            'es_estudiante_activo' => true,
            'carrera' => 'Sistemas',
        ]);
        $user = User::create([
            'nombres' => 'Smoke',
            'apellidos' => 'Tester',
            'correo_institucional' => $correo,
            'password' => bcrypt('PassInicial123*'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        // 1. Login inválido y login válido -> token
        $this->postJson('/api/auth/login', [
            'correo' => 'externo@gmail.com',
            'contrasena' => 'PassInicial123*',
        ])->assertStatus(422);

        $this->postJson('/api/auth/login', [
            'correo' => $correo,
            'contrasena' => 'WrongPassword999',
        ])->assertStatus(401);

        $loginRes = $this->postJson('/api/auth/login', [
            'correo' => $correo,
            'contrasena' => 'PassInicial123*',
        ]);
        $loginRes->assertStatus(200)->assertJsonPath('status', 'success');
        $token = $loginRes->json('token');
        $this->assertIsString($token);
        $this->assertNotEmpty($token);

        // 2. Recuperación de contraseña (sin correo real: Mail::fake / Http::fake)
        $this->postJson('/api/auth/enviar-codigo', [
            'correo' => $correo,
        ])->assertStatus(200)->assertJsonPath('status', 'success');

        $registroCodigo = CodigoRecuperacion::where('correo', $correo)->latest()->first();
        $this->assertNotNull($registroCodigo);

        // El código en BD debe almacenarse con hash, nunca en texto plano
        $this->assertNotEquals(6, strlen($registroCodigo->codigo));

        $codigoPlano = null;
        Mail::assertSent(CodigoRecuperacionMail::class, function (CodigoRecuperacionMail $mail) use (&$codigoPlano) {
            $codigoPlano = $mail->codigo;
            return true;
        });
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', (string) $codigoPlano);

        $this->postJson('/api/auth/verificar-codigo', [
            'correo' => $correo,
            'codigo' => $codigoPlano,
        ])->assertStatus(200)->assertJsonPath('valido', true);

        $this->postJson('/api/auth/recuperar', [
            'correo' => $correo,
            'codigo' => $codigoPlano,
            'contrasena' => 'NuevaClave456*',
            'contrasena_confirmation' => 'NuevaClave456*',
        ])->assertStatus(200)->assertJsonPath('status', 'success');

        // Confirmar que la nueva clave autentica correctamente
        $loginNuevoRes = $this->postJson('/api/auth/login', [
            'correo' => $correo,
            'contrasena' => 'NuevaClave456*',
        ]);
        $loginNuevoRes->assertStatus(200);
        $token = $loginNuevoRes->json('token');
        $headers = ['Authorization' => "Bearer {$token}"];

        // Si Brevo REST no tiene API key en testing, se debió encolar/enviar via Mail::fake
        if (empty(env('BREVO_API_KEY'))) {
            Mail::assertSent(CodigoRecuperacionMail::class);
        }

        // 3. Guardar y obtener CV con foto base64 y PDF
        $png1x1 = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $validPdf = 'data:application/pdf;base64,' . base64_encode("%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF");

        $this->withHeaders($headers)->postJson('/api/cv/guardar', [
            'pdf_base64' => $validPdf,
            'titulo_cv' => 'CV_Smoke',
            'perfil' => [
                'nombre' => 'Smoke Tester',
                'email' => $correo,
                'fotoUrl' => $png1x1,
            ],
            'objetivos' => ['objetivo' => 'Calidad'],
            'logros' => ['habilidades' => 'Laravel, Vue'],
        ])->assertStatus(200)->assertJsonPath('titulo_cv', 'CV_Smoke');

        $this->withHeaders($headers)->getJson("/api/cv/obtener/{$user->id}")
            ->assertStatus(200)
            ->assertJsonPath('tiene_cv', true);

        // 4. Crear, editar y eliminar Informe Final con anexos (multipart + https externo)
        $anexoPdf = UploadedFile::fake()->create('anexo_smoke.pdf', 16, 'application/pdf');
        $informeRes = $this->withHeaders($headers)->post('/api/informes-finales', [
            'institucion' => 'Empresa Smoke',
            'presentacion' => 'Presentacion smoke',
            'generalidades' => 'Generalidades smoke',
            'procedimiento_pasantia' => 'Procedimiento smoke',
            'descripcion_empresa' => 'Descripcion empresa smoke',
            'descripcion_pasantia' => 'Descripcion pasantia smoke',
            'archivos' => [$anexoPdf],
            'anexos' => [
                ['nombre' => 'Guia Externa', 'url' => 'https://repositorio.ugb.edu.sv/guia.pdf'],
            ],
        ]);
        $informeRes->assertStatus(201);
        $informeId = $informeRes->json('data.id');
        $anexosGuardados = $informeRes->json('data.anexos');
        $this->assertCount(2, $anexosGuardados);

        $this->withHeaders($headers)->putJson("/api/informes-finales/{$informeId}", [
            'institucion' => 'Empresa Smoke Editada',
            'anexos' => $anexosGuardados,
        ])->assertStatus(200)->assertJsonPath('data.institucion', 'Empresa Smoke Editada');

        $this->withHeaders($headers)->deleteJson("/api/informes-finales/{$informeId}")
            ->assertStatus(200);

        // 5. Crear y listar portafolio
        $this->withHeaders($headers)->postJson('/api/portafolio', [
            'titulo' => 'GitHub Smoke',
            'link' => 'github.com/smoke-tester',
        ])->assertStatus(201)->assertJsonPath('data.link_portafolio', 'https://github.com/smoke-tester');

        $this->withHeaders($headers)->getJson('/api/portafolio')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // 6. Subir evidencias en reportes (base64 + multipart imagenes[])
        $imgEvidencia = UploadedFile::fake()->image('evidencia_smoke.png', 10, 10);
        $reporteRes = $this->withHeaders($headers)->post('/api/reportes', [
            'area_pasantia' => 'Sistemas',
            'nombre_pasante' => 'Smoke Tester',
            'mes' => 'Marzo',
            'fecha_inicio' => '2026-03-01',
            'fecha_fin' => '2026-03-31',
            'objetivo' => 'Objetivo smoke',
            'imagenes' => [$imgEvidencia],
            'actividades' => [
                [
                    'actividad' => 'Pruebas integrales',
                    'fecha' => '2026-03-15',
                    'resultado_aprendizaje' => 'Verificacion completa',
                ],
            ],
        ]);
        $reporteRes->assertStatus(201);
        $evidencias = $reporteRes->json('data.evidencias');
        $this->assertCount(1, $evidencias);
        $this->assertStringStartsWith('/api/storage/reportes/evidencias/', $evidencias[0]);

        // 7. Contador de notificaciones autenticado (2 automaticas previas: informe + reporte, mas 1 manual = 3)
        $conteoPrevio = (int) $this->withHeaders($headers)
            ->getJson('/api/notificaciones/contador')
            ->assertStatus(200)
            ->json('no_leidas_count');

        Notificacion::create([
            'user_id' => $user->id,
            'titulo' => 'Notificacion Smoke',
            'mensaje' => 'Mensaje de prueba',
            'tipo' => 'general',
        ]);

        $this->withHeaders($headers)->getJson('/api/notificaciones/contador')
            ->assertStatus(200)
            ->assertJsonPath('user_id', $user->id)
            ->assertJsonPath('no_leidas_count', $conteoPrevio + 1);

        // 8. Logout y rechazo inmediato del token revocado
        $this->withHeaders($headers)->postJson('/api/auth/logout')
            ->assertStatus(200);

        $this->withHeaders($headers)->getJson('/api/notificaciones/contador')
            ->assertStatus(401);
    }
}
