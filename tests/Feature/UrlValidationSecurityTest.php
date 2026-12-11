<?php

namespace Tests\Feature;

use App\Models\Estudiante;
use App\Models\InformeFinal;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class UrlValidationSecurityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->artisan('migrate');
    }

    private function crearUsuarioAutenticado(): array
    {
        $correo = 'carlos.mendez' . uniqid() . '@ugb.edu.sv';
        Estudiante::create([
            'codigo_estudiante' => explode('@', $correo)[0],
            'nombres' => 'Carlos',
            'apellidos' => 'Mendez',
            'correo_principal' => $correo,
            'correo_secundario' => $correo,
            'es_estudiante_activo' => true,
        ]);

        $user = User::create([
            'nombres' => 'Carlos',
            'apellidos' => 'Mendez',
            'correo_institucional' => $correo,
            'password' => bcrypt('Secret123*'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        return [$user, JwtService::generarToken($user)];
    }

    private function payloadInformeBase(int $userId): array
    {
        return [
            'user_id' => $userId,
            'nombre_pasante' => 'Carlos Mendez',
            'institucion' => 'Universidad Gerardo Barrios',
            'presentacion' => 'Presentacion valida',
            'generalidades' => 'Generalidades validas',
            'procedimiento_pasantia' => 'Procedimiento valido',
            'descripcion_empresa' => 'Empresa valida',
            'descripcion_pasantia' => 'Pasantia valida',
        ];
    }

    public function test_portafolio_rechaza_esquemas_peligrosos_y_normaliza_dominio_sin_esquema(): void
    {
        [$user, $token] = $this->crearUsuarioAutenticado();
        $headers = ['Authorization' => "Bearer {$token}"];

        foreach ([
            'javascript:alert(1)',
            'http:javascript:alert(1)',
            'data:text/html,<script>alert(1)</script>',
        ] as $payloadPeligroso) {
            $resStore = $this->withHeaders($headers)->postJson('/api/portafolio', [
                'usuario_id' => $user->id,
                'titulo' => 'Prueba XSS',
                'link' => $payloadPeligroso,
            ]);
            $resStore->assertStatus(422);

            $resGuardar = $this->withHeaders($headers)->postJson('/api/portafolio/guardar', [
                'usuario_id' => $user->id,
                'link_portafolio' => $payloadPeligroso,
            ]);
            $resGuardar->assertStatus(422);
        }

        $resValido = $this->withHeaders($headers)->postJson('/api/portafolio', [
            'usuario_id' => $user->id,
            'titulo' => 'GitHub',
            'link' => 'github.com/x',
        ]);

        $resValido->assertStatus(201)
            ->assertJsonPath('data.link_portafolio', 'https://github.com/x');

        $portafolioId = $resValido->json('data.id');

        $resUpdateInvalido = $this->withHeaders($headers)->putJson("/api/portafolio/{$portafolioId}", [
            'titulo' => 'GitHub',
            'link' => 'javascript:alert(2)',
        ]);
        $resUpdateInvalido->assertStatus(422);

        $this->assertDatabaseHas('portafolios', [
            'id' => $portafolioId,
            'link_portafolio' => 'https://github.com/x',
        ]);
    }

    public function test_informe_final_acepta_payload_multipart_del_frontend(): void
    {
        [$user, $token] = $this->crearUsuarioAutenticado();
        $headers = ['Authorization' => "Bearer {$token}"];

        $archivoPdf = UploadedFile::fake()->create('evidencia_front.pdf', 32, 'application/pdf');
        $archivoImg = UploadedFile::fake()->image('captura.png', 10, 10);

        $payload = array_merge($this->payloadInformeBase($user->id), [
            'estado' => 'Enviado',
            'reportes_ids' => json_encode([]),
            'presupuesto_columnas' => json_encode(['Ene.', 'Feb.']),
            'presupuesto_items' => json_encode([
                ['gasto' => 'Comida', 'orden' => 1, 'montos' => ['Ene.' => 20, 'Feb.' => 25], 'total' => 45],
            ]),
            'archivos' => [$archivoPdf, $archivoImg],
            'anexos_meta' => json_encode([
                ['nombre' => 'evidencia_front.pdf', 'tipo' => 'pdf', 'es_imagen' => false, 'url' => ''],
                ['nombre' => 'captura.png', 'tipo' => 'png', 'es_imagen' => true, 'url' => 'data:image/png;base64,iVBORw0KGgo='],
            ]),
        ]);

        $res = $this->withHeaders($headers)->post('/api/informes-finales', $payload);

        $res->assertStatus(201);
        $informe = InformeFinal::findOrFail($res->json('data.id'));
        $this->assertCount(2, $informe->anexos);
        $this->assertStringStartsWith('/api/storage/informes_finales/anexos/', $informe->anexos[0]['url']);
    }

    public function test_informe_final_rechaza_urls_peligrosas_y_traversal_codificado_en_anexos(): void
    {
        [$user, $token] = $this->crearUsuarioAutenticado();
        $headers = ['Authorization' => "Bearer {$token}"];

        foreach ([
            'javascript:alert(1)',
            'http:javascript:alert(1)',
            'data:text/html,<script>alert(1)</script>',
            'data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9ImFsZXJ0KDEpIj48L3N2Zz4=',
            '//evil.com/anexo.pdf',
            'http://inseguro.example.com/archivo.pdf',
            '/api/storage/informes_finales/anexos/doc.pdf',
            '/storage/informes_finales/anexos/doc.pdf',
            '/api/storage/cvs/1/ajeno.pdf',
            '/api/storage/informes_finales/anexos/../../cvs/1/ajeno.pdf',
            '/api/storage/informes_finales/anexos/%2e%2e/ajeno.pdf',
            '/api/storage/informes_finales/anexos/%252e%252e/ajeno.pdf',
            '/api/storage/informes_finales/anexos/sub%2farchivo.pdf',
            '/api/storage/informes_finales/anexos/a\\b.pdf',
        ] as $urlInvalida) {
            $res = $this->withHeaders($headers)->postJson('/api/informes-finales', array_merge($this->payloadInformeBase($user->id), [
                'anexos' => [
                    ['nombre' => 'malicioso.pdf', 'url' => $urlInvalida],
                ],
            ]));
            $res->assertStatus(422);
        }

        $resValido = $this->withHeaders($headers)->postJson('/api/informes-finales', array_merge($this->payloadInformeBase($user->id), [
            'anexos' => [
                ['nombre' => 'externo.pdf', 'url' => 'https://repositorio.ugb.edu.sv/doc.pdf'],
            ],
        ]));

        $resValido->assertStatus(201);
        $informe = InformeFinal::findOrFail($resValido->json('data.id'));
        $this->assertCount(1, $informe->anexos);
    }

    public function test_informe_final_aislamiento_idor_en_store_update_y_destroy_compartido(): void
    {
        [$userA, $tokenA] = $this->crearUsuarioAutenticado();
        [$userB, $tokenB] = $this->crearUsuarioAutenticado();
        $headersA = ['Authorization' => "Bearer {$tokenA}"];
        $headersB = ['Authorization' => "Bearer {$tokenB}"];

        Storage::disk('public')->put('informes_finales/anexos/archivo_b.pdf', 'contenido-b');
        Storage::disk('public')->put('informes_finales/anexos/compartido.pdf', 'contenido-compartido');

        $informeB = InformeFinal::create(array_merge($this->payloadInformeBase($userB->id), [
            'estado' => 'Borrador',
            'anexos' => [
                ['nombre' => 'archivo_b.pdf', 'url' => '/api/storage/informes_finales/anexos/archivo_b.pdf', 'tipo' => 'pdf'],
                ['nombre' => 'compartido.pdf', 'url' => '/api/storage/informes_finales/anexos/compartido.pdf', 'tipo' => 'pdf'],
            ],
        ]));

        $informeA = InformeFinal::create(array_merge($this->payloadInformeBase($userA->id), [
            'estado' => 'Borrador',
            'anexos' => [
                ['nombre' => 'compartido.pdf', 'url' => '/api/storage/informes_finales/anexos/compartido.pdf', 'tipo' => 'pdf'],
            ],
        ]));

        // (a) Usuario A no puede adjuntar archivo_b.pdf ni en store ni en update
        $this->withHeaders($headersA)->postJson('/api/informes-finales', array_merge($this->payloadInformeBase($userA->id), [
            'anexos' => [
                ['nombre' => 'archivo_b.pdf', 'url' => '/api/storage/informes_finales/anexos/archivo_b.pdf'],
            ],
        ]))->assertStatus(422);

        $this->withHeaders($headersA)->putJson("/api/informes-finales/{$informeA->id}", [
            'anexos' => [
                ['nombre' => 'archivo_b.pdf', 'url' => '/api/storage/informes_finales/anexos/archivo_b.pdf'],
            ],
        ])->assertStatus(422);

        // (c) Update que reenvia los anexos ya guardados del propio informe A sigue funcionando (200)
        $this->withHeaders($headersA)->putJson("/api/informes-finales/{$informeA->id}", [
            'anexos' => [
                ['nombre' => 'compartido.pdf', 'url' => '/api/storage/informes_finales/anexos/compartido.pdf', 'tipo' => 'pdf'],
            ],
        ])->assertStatus(200);

        // (b) Borrar informe A no elimina compartido.pdf mientras informe B lo siga referenciando
        $this->withHeaders($headersA)->deleteJson("/api/informes-finales/{$informeA->id}")
            ->assertStatus(200);
        Storage::disk('public')->assertExists('informes_finales/anexos/compartido.pdf');
        Storage::disk('public')->assertExists('informes_finales/anexos/archivo_b.pdf');

        // Al borrar el ultimo informe que lo referencia (B), ahora si se limpia
        $this->withHeaders($headersB)->deleteJson("/api/informes-finales/{$informeB->id}")
            ->assertStatus(200);
        Storage::disk('public')->assertMissing('informes_finales/anexos/compartido.pdf');
        Storage::disk('public')->assertMissing('informes_finales/anexos/archivo_b.pdf');
    }

    public function test_informe_final_update_preserva_anexos_existentes_normaliza_legacy_y_rechaza_solo_nuevo_invalido(): void
    {
        [$user, $token] = $this->crearUsuarioAutenticado();
        $headers = ['Authorization' => "Bearer {$token}"];

        $informe = InformeFinal::create(array_merge($this->payloadInformeBase($user->id), [
            'estado' => 'Borrador',
            'anexos' => [
                ['nombre' => 'legacy_http.pdf', 'url' => 'http://legacy.example.com/a.pdf', 'tipo' => 'pdf'],
                ['nombre' => 'legacy_storage.pdf', 'url' => '/storage/informes_finales/anexos/old.pdf', 'tipo' => 'pdf'],
                ['nombre' => 'Archivo 1', 'tipo' => 'archivo'],
            ],
        ]));

        $resUpdateValido = $this->withHeaders($headers)->putJson("/api/informes-finales/{$informe->id}", [
            'anexos' => [
                ['nombre' => 'legacy_http.pdf', 'url' => 'http://legacy.example.com/a.pdf', 'tipo' => 'pdf'],
                ['nombre' => 'legacy_storage.pdf', 'url' => 'storage/informes_finales/anexos/old.pdf', 'tipo' => 'pdf'],
                ['nombre' => 'Archivo 1', 'tipo' => 'archivo'],
            ],
        ]);

        $resUpdateValido->assertStatus(200);
        $informe->refresh();
        $urlsGuardadas = array_values(array_filter(array_map(
            fn ($item) => is_array($item) ? ($item['url'] ?? null) : null,
            $informe->anexos
        )));
        $this->assertContains('http://legacy.example.com/a.pdf', $urlsGuardadas);
        $this->assertContains('/api/storage/informes_finales/anexos/old.pdf', $urlsGuardadas);

        $resUpdateInvalido = $this->withHeaders($headers)->putJson("/api/informes-finales/{$informe->id}", [
            'anexos' => [
                ['nombre' => 'legacy_http.pdf', 'url' => 'http://legacy.example.com/a.pdf', 'tipo' => 'pdf'],
                ['nombre' => 'xss.pdf', 'url' => 'javascript:alert(1)'],
            ],
        ]);

        $resUpdateInvalido->assertStatus(422);
    }

    public function test_informe_final_base64_grande_mayor_a_5mb_procesa_sin_error_pcre(): void
    {
        [$user, $token] = $this->crearUsuarioAutenticado();
        $headers = ['Authorization' => "Bearer {$token}"];

        $binario5Mb = "%PDF-1.4\n" . str_repeat('A', 5 * 1024 * 1024);
        $dataUri5Mb = 'data:application/pdf;base64,' . base64_encode($binario5Mb);

        $res = $this->withHeaders($headers)->postJson('/api/informes-finales', array_merge($this->payloadInformeBase($user->id), [
            'anexos' => [$dataUri5Mb],
        ]));

        $res->assertStatus(201);
        $informe = InformeFinal::findOrFail($res->json('data.id'));
        $this->assertCount(1, $informe->anexos);
        $this->assertStringStartsWith('/api/storage/informes_finales/anexos/', $informe->anexos[0]['url']);
    }

    public function test_informe_final_destroy_no_elimina_archivos_fuera_de_anexos(): void
    {
        [$user, $token] = $this->crearUsuarioAutenticado();
        $headers = ['Authorization' => "Bearer {$token}"];

        Storage::disk('public')->put('cvs/1/ajeno.pdf', 'cv-protegido');
        Storage::disk('public')->put('informes_finales/anexos/propio.pdf', 'anexo-propio');

        $informe = InformeFinal::create(array_merge($this->payloadInformeBase($user->id), [
            'estado' => 'Borrador',
            'anexos' => [
                '/api/storage/cvs/1/ajeno.pdf',
                '/api/storage/informes_finales/anexos/propio.pdf',
            ],
        ]));

        $res = $this->withHeaders($headers)->deleteJson("/api/informes-finales/{$informe->id}");

        $res->assertStatus(200);
        Storage::disk('public')->assertExists('cvs/1/ajeno.pdf');
        Storage::disk('public')->assertMissing('informes_finales/anexos/propio.pdf');
    }

    public function test_logout_devuelve_200_con_mensajes_distintos_y_revoca_token_cuando_cache_funciona(): void
    {
        [, $tokenOk] = $this->crearUsuarioAutenticado();

        $resOk = $this->withHeaders(['Authorization' => "Bearer {$tokenOk}"])
            ->postJson('/api/auth/logout');

        $resOk->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'revocado' => true,
            ]);
        $this->assertStringContainsString('token destruido', $resOk->json('mensaje'));
        $this->assertTrue(JwtService::esTokenRevocado($tokenOk));
        $this->assertNull(JwtService::validarToken($tokenOk));

        $this->withHeaders(['Authorization' => "Bearer {$tokenOk}"])
            ->getJson('/api/pasante/estado')
            ->assertStatus(401);

        [, $tokenFail] = $this->crearUsuarioAutenticado();
        Cache::shouldReceive('has')->andReturn(false);
        Cache::shouldReceive('put')->once()->andThrow(new \ErrorException('Disk full'));
        Log::shouldReceive('error')->once();

        $resFail = $this->withHeaders(['Authorization' => "Bearer {$tokenFail}"])
            ->postJson('/api/auth/logout');

        $resFail->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'revocado' => false,
            ]);
        $this->assertStringNotContainsString('token destruido', $resFail->json('mensaje'));
    }
}
