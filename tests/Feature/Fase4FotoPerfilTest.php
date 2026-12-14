<?php

namespace Tests\Feature;

use App\Http\Controllers\FotoPerfilController;
use App\Models\AsignacionSupervision;
use App\Models\Estudiante;
use App\Models\FotoPerfil;
use App\Models\Pasante;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class Fase4FotoPerfilTest extends TestCase
{
    use RefreshDatabase;

    private function crearImagenBinaria(string $formato, int $ancho = 40, int $alto = 30): string
    {
        $im = imagecreatetruecolor($ancho, $alto);
        $azul = imagecolorallocate($im, 0, 11, 88);
        imagefilledrectangle($im, 0, 0, $ancho, $alto, $azul);

        ob_start();
        match ($formato) {
            'jpeg' => imagejpeg($im, null, 90),
            'png' => imagepng($im),
            'webp' => imagewebp($im, null, 90),
            'gif' => imagegif($im),
        };
        $bytes = ob_get_clean();
        imagedestroy($im);

        return is_string($bytes) ? $bytes : '';
    }

    private function crearPersonal(string $correo, string $rol, string $nombres, string $apellidos): array
    {
        $user = User::create([
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => $rol,
            'estado' => 'activo',
        ]);

        PersonalAdministrativo::create([
            'user_id' => $user->id,
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_institucional' => $correo,
            'cargo' => $rol === 'vice_decano' ? 'Vicedecano' : 'Supervisor',
            'rol' => $rol,
            'estado' => 'activo',
        ]);

        return [
            'user' => $user,
            'headers' => ['Authorization' => 'Bearer '.JwtService::generarToken($user)],
        ];
    }

    private function crearEstudianteConAsignacion(string $codigo, ?int $supervisorId = null): array
    {
        $correo = strtolower($codigo).'@ugb.edu.sv';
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
            'carrera' => 'Sistemas',
        ]);

        $pasante = Pasante::create([
            'user_id' => $user->id,
            'estudiante_id' => $est->id,
            'supervisor_id' => $supervisorId,
            'area' => 'Sistemas',
            'tipo_pasantia' => 'interna',
            'estado' => 'en_proceso',
        ]);

        if ($supervisorId !== null) {
            AsignacionSupervision::create([
                'pasante_id' => $pasante->id,
                'supervisor_id' => $supervisorId,
                'asignado_por_id' => $supervisorId,
                'estado' => 'activa',
                'fecha_asignacion' => now(),
            ]);
        }

        return [
            'user' => $user,
            'pasante' => $pasante,
            'headers' => ['Authorization' => 'Bearer '.JwtService::generarToken($user)],
        ];
    }

    public function test_acepta_jpg_png_webp_redimensiona_a_512_quita_exif_y_no_cambia_foto_de_otro(): void
    {
        $sup = $this->crearPersonal('sup.foto@ugb.edu.sv', 'supervisor', 'Emerson', 'Foto');
        $otro = $this->crearPersonal('otro.foto@ugb.edu.sv', 'supervisor', 'Otro', 'Usuario');

        // El otro usuario ya tiene su propia foto WEBP guardada; nadie más puede sobrescribirla
        $webpOtro = $this->crearImagenBinaria('webp', 120, 120);
        $this->withHeaders($otro['headers'])->post('/api/perfil/foto', [
            'foto' => UploadedFile::fake()->createWithContent('otro.webp', $webpOtro),
        ])->assertStatus(200);
        $hashOriginalOtro = (string) FotoPerfil::where('user_id', $otro['user']->id)->value('hash');

        // PNG válido aceptado
        $png = $this->crearImagenBinaria('png', 200, 100);
        $this->withHeaders($sup['headers'])->post('/api/perfil/foto', [
            'foto' => UploadedFile::fake()->createWithContent('perfil.png', $png),
        ])->assertStatus(200)->assertJsonPath('ancho', 200)->assertJsonPath('alto', 100);

        // Imagen grande (1024x512 JPEG con cabecera EXIF APP1) + intento de suplantar user_id => debe reducirse a <= 512 px en WEBP sin EXIF
        $jpeg = $this->crearImagenBinaria('jpeg', 1024, 512);
        $exifApp1 = "\xff\xe1\x00\x16Exif\x00\x00II*\x00\x08\x00\x00\x00\x00\x00\x00\x00\x00\x00";
        $jpegConExif = substr($jpeg, 0, 2).$exifApp1.substr($jpeg, 2);
        $archivo = UploadedFile::fake()->createWithContent('camara.jpg', $jpegConExif);

        $res = $this->withHeaders($sup['headers'])->post('/api/perfil/foto', [
            'user_id' => $otro['user']->id,
            'foto' => $archivo,
        ]);

        $res->assertStatus(200)
            ->assertJsonPath('exito', true)
            ->assertJsonPath('ancho', 512)
            ->assertJsonPath('alto', 256);

        $fotoUrl = (string) $res->json('foto_url');
        $this->assertStringStartsWith('/api/perfil/foto/'.$sup['user']->id.'?v=', $fotoUrl);

        // La foto del otro usuario permanece intacta (mismo hash)
        $this->assertSame($hashOriginalOtro, (string) FotoPerfil::where('user_id', $otro['user']->id)->value('hash'));
        $this->assertDatabaseHas('fotos_perfil', [
            'user_id' => $sup['user']->id,
            'mime' => 'image/webp',
            'ancho' => 512,
            'alto' => 256,
        ]);

        // Verificar que la foto servida es WEBP real, <= 512 px y sin datos EXIF
        $getRes = $this->withHeaders($sup['headers'])->get($fotoUrl);
        $getRes->assertStatus(200)
            ->assertHeader('Content-Type', 'image/webp');
        $cacheControl = strtolower((string) $getRes->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $cacheControl);
        $contenidoWebp = (string) $getRes->getContent();
        $this->assertStringNotContainsString('Exif', $contenidoWebp);
        $infoWebp = getimagesizefromstring($contenidoWebp);
        $this->assertIsArray($infoWebp);
        $this->assertLessThanOrEqual(512, max($infoWebp[0], $infoWebp[1]));
        $this->assertSame('image/webp', $infoWebp['mime']);
        if (function_exists('exif_read_data') && filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL)) {
            $uriWebp = 'data://application/octet-stream;base64,'.base64_encode($contenidoWebp);
            $exifLeido = null;
            $prevHandler = set_error_handler(
                static fn (int $severity, string $message): bool => ($severity & error_reporting()) !== 0 || $message === ''
            );
            try {
                $exifLeido = exif_read_data($uriWebp);
            } finally {
                if (restore_error_handler() === false && $prevHandler !== null) {
                    $this->fail('No se pudo restaurar el manejador de errores tras exif_read_data.');
                }
            }
            $this->assertFalse($exifLeido);
        }

        // Cache condicional 304 Not Modified con ETag
        $etag = $getRes->headers->get('ETag');
        $this->withHeaders(array_merge($sup['headers'], ['If-None-Match' => $etag]))
            ->get($fotoUrl)
            ->assertStatus(304);
    }

    public function test_rechaza_svg_gif_jpg_falso_y_mayor_de_2mb(): void
    {
        $sup = $this->crearPersonal('val.foto@ugb.edu.sv', 'supervisor', 'Val', 'Foto');

        $svgDisfrazado = UploadedFile::fake()->createWithContent(
            'avatar.png',
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'
        );
        $this->withHeaders($sup['headers'])
            ->postJson('/api/perfil/foto', ['foto' => $svgDisfrazado])
            ->assertStatus(422);

        $gifBytes = $this->crearImagenBinaria('gif', 40, 40);
        $gifArchivo = UploadedFile::fake()->createWithContent('animado.gif', $gifBytes);
        $this->withHeaders($sup['headers'])
            ->postJson('/api/perfil/foto', ['foto' => $gifArchivo])
            ->assertStatus(422);

        $gifComoJpg = UploadedFile::fake()->createWithContent('gif_renombrado.jpg', $gifBytes);
        $this->withHeaders($sup['headers'])
            ->postJson('/api/perfil/foto', ['foto' => $gifComoJpg])
            ->assertStatus(422);

        $textoFalso = UploadedFile::fake()->createWithContent('fake.jpg', 'NO ES UNA IMAGEN REAL');
        $this->withHeaders($sup['headers'])
            ->postJson('/api/perfil/foto', ['foto' => $textoFalso])
            ->assertStatus(422);

        $muyGrande = UploadedFile::fake()->createWithContent('grande.webp', str_repeat('A', FotoPerfilController::MAX_BYTES + 10));
        $this->withHeaders($sup['headers'])
            ->postJson('/api/perfil/foto', ['foto' => $muyGrande])
            ->assertStatus(422);
    }

    public function test_control_de_acceso_borrado_ajeno_y_listados_con_url_versionada_sin_base64(): void
    {
        $supA = $this->crearPersonal('supa.f4@ugb.edu.sv', 'supervisor', 'Sup', 'A');
        $supB = $this->crearPersonal('supb.f4@ugb.edu.sv', 'supervisor', 'Sup', 'B');
        $vice = $this->crearPersonal('vice.f4@ugb.edu.sv', 'vice_decano', 'Vice', 'F4');
        $pasanteAsignadoA = $this->crearEstudianteConAsignacion('SMF410', $supA['user']->id);
        $pasanteLibre = $this->crearEstudianteConAsignacion('SMF411', null);
        $pasanteDeSupB = $this->crearEstudianteConAsignacion('SMF412', $supB['user']->id);

        $png = $this->crearImagenBinaria('png', 200, 200);
        $subidaSup = $this->withHeaders($supA['headers'])->post('/api/perfil/foto', [
            'foto' => UploadedFile::fake()->createWithContent('sup.png', $png),
        ]);
        $subidaSup->assertStatus(200);
        $urlSup = (string) $subidaSup->json('foto_url');

        // Sin token 401; dueño, pasante asignado a ese supervisor y vicedecano pueden verla
        $this->flushHeaders();
        $this->getJson($urlSup)->assertStatus(401);
        $this->withHeaders($supA['headers'])->get($urlSup)->assertStatus(200);
        $this->withHeaders($pasanteAsignadoA['headers'])->get($urlSup)->assertStatus(200);
        $this->withHeaders($vice['headers'])->get($urlSup)->assertStatus(200);

        // Otro estudiante (libre o asignado a otro supervisor) y otro supervisor reciben 403; ID no numérico 404
        $this->withHeaders($pasanteLibre['headers'])->get($urlSup)->assertStatus(403);
        $this->withHeaders($pasanteDeSupB['headers'])->get($urlSup)->assertStatus(403);
        $this->withHeaders($supB['headers'])->get($urlSup)->assertStatus(403);
        $this->withHeaders($vice['headers'])->getJson('/api/perfil/foto/no-numerico')->assertStatus(404);

        // Vicedecano sube WEBP -> lo ve el dueño; supA, supB y pasantes reciben 403
        $webp = $this->crearImagenBinaria('webp', 120, 120);
        $subidaVice = $this->withHeaders($vice['headers'])->post('/api/perfil/foto', [
            'foto' => UploadedFile::fake()->createWithContent('vice.webp', $webp),
        ]);
        $subidaVice->assertStatus(200);
        $urlVice = (string) $subidaVice->json('foto_url');

        $this->withHeaders($vice['headers'])->get($urlVice)->assertStatus(200);
        $this->withHeaders($supA['headers'])->get($urlVice)->assertStatus(403);
        $this->withHeaders($pasanteAsignadoA['headers'])->get($urlVice)->assertStatus(403);

        // Listados y resumen devuelven URL versionada, nunca base64
        $resumenSup = $this->withHeaders($supA['headers'])->getJson('/api/supervision/resumen');
        $resumenSup->assertStatus(200)
            ->assertJsonPath('perfil.foto_url', $urlSup);
        $this->assertStringNotContainsString('data:image', $resumenSup->getContent());

        $listaSupervisores = $this->withHeaders($vice['headers'])->getJson('/api/supervision/supervisores');
        $listaSupervisores->assertStatus(200)
            ->assertJsonPath('data.0.foto_url', $urlSup);
        $this->assertStringNotContainsString('data:image', $listaSupervisores->getContent());

        // Eliminar foto propia e ignorar user_id ajeno en DELETE (la foto del vicedecano no se borra)
        $this->withHeaders($supA['headers'])
            ->deleteJson('/api/perfil/foto', ['user_id' => $vice['user']->id])
            ->assertStatus(200)
            ->assertJsonPath('foto_url', null);

        $this->assertDatabaseMissing('fotos_perfil', ['user_id' => $supA['user']->id]);
        $this->assertDatabaseHas('fotos_perfil', ['user_id' => $vice['user']->id]);
        $this->withHeaders($supA['headers'])->getJson('/api/perfil/foto/'.$supA['user']->id)->assertStatus(404);
    }

    public function test_limite_subidas_y_extraccion_stream_estilo_postgres(): void
    {
        // Validar que extraerContenidoBinario soporta stream resources como PostgreSQL bytea
        $bin = $this->crearImagenBinaria('webp', 32, 32);
        $stream = filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL)
            ? fopen('data://application/octet-stream;base64,'.base64_encode($bin), 'rb')
            : false;
        if ($stream === false) {
            $this->markTestSkipped('allow_url_fopen desactivado');
        }

        try {
            $modelo = new FotoPerfil;
            $modelo->setRawAttributes(['contenido' => $stream]);
            $this->assertSame($bin, $modelo->extraerContenidoBinario());
        } finally {
            fclose($stream);
        }

        // Validar límite de subidas por usuario (10 por minuto => intento 11 devuelve 429)
        $sup = $this->crearPersonal('limit.f4@ugb.edu.sv', 'supervisor', 'Lim', 'Foto');
        $png = $this->crearImagenBinaria('png', 20, 20);

        for ($i = 1; $i <= 10; $i++) {
            $this->withHeaders($sup['headers'])->post('/api/perfil/foto', [
                'foto' => UploadedFile::fake()->createWithContent("a{$i}.png", $png),
            ])->assertStatus(200);
        }

        $this->withHeaders($sup['headers'])->post('/api/perfil/foto', [
            'foto' => UploadedFile::fake()->createWithContent('a11.png', $png),
        ])->assertStatus(429);
    }

    public function test_registra_warning_sin_datos_personales_cuando_gd_no_puede_decodificar_jpeg(): void
    {
        $sup = $this->crearPersonal('gd.fail@ugb.edu.sv', 'supervisor', 'Gd', 'Fallo');

        // Cabecera JPEG válida (SOI + APP0 + SOF0 40x30) pero sin tablas/scan SOS para forzar fallo en imagecreatefromstring
        $jpegIncompleto = "\xff\xd8\xff\xe0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00"
            ."\xff\xc0\x00\x0b\x08\x00\x1e\x00\x28\x01\x01\x11\x00"
            ."\xff\xd9";

        Log::spy();

        $this->withHeaders($sup['headers'])->postJson('/api/perfil/foto', [
            'foto' => UploadedFile::fake()->createWithContent('corrupto.jpg', $jpegIncompleto),
        ])->assertStatus(422)
            ->assertJsonPath('mensaje', 'No se pudo decodificar ni optimizar la imagen enviada.');

        Log::shouldHaveReceived('warning')
            ->once()
            ->withArgs(function (string $mensaje, array $contexto): bool {
                return str_contains($mensaje, 'GD no pudo decodificar')
                    && ($contexto['mime'] ?? null) === 'image/jpeg'
                    && is_string($contexto['error'] ?? null)
                    && $contexto['error'] !== ''
                    && ! array_key_exists('user_id', $contexto)
                    && ! array_key_exists('correo', $contexto);
            });
    }
}
