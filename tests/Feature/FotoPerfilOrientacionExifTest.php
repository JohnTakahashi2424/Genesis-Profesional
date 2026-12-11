<?php

namespace Tests\Feature;

use App\Models\FotoPerfil;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class FotoPerfilOrientacionExifTest extends TestCase
{
    use RefreshDatabase;

    private function crearJpegBase(int $ancho = 120, int $alto = 60): string
    {
        $im = imagecreatetruecolor($ancho, $alto);
        $azul = imagecolorallocate($im, 0, 11, 88);
        $rojo = imagecolorallocate($im, 220, 20, 20);
        imagefilledrectangle($im, 0, 0, $ancho - 1, $alto - 1, $azul);
        // Bloque marcador en esquina superior izquierda para distinguir 0 vs 180 y 90 CW vs 90 CCW
        imagefilledrectangle($im, 0, 0, 29, 19, $rojo);

        ob_start();
        imagejpeg($im, null, 95);
        $bytes = ob_get_clean();
        imagedestroy($im);

        return is_string($bytes) ? $bytes : '';
    }

    private function insertarSegmentoApp1(string $jpeg, string $payloadApp1, ?int $longitudDeclarada = null): string
    {
        $len = $longitudDeclarada ?? (strlen($payloadApp1) + 2);

        return substr($jpeg, 0, 2)."\xff\xe1".pack('n', $len).$payloadApp1.substr($jpeg, 2);
    }

    private function construirTiffOrientacion(string $endian, int $orientacion): string
    {
        $u16 = $endian === 'II' ? 'v' : 'n';
        $u32 = $endian === 'II' ? 'V' : 'N';
        $entradaIfd = pack($u16, 0x0112)
            .pack($u16, 3)
            .pack($u32, 1)
            .pack($u16, $orientacion)
            .pack($u16, 0);

        return $endian
            .pack($u16, 42)
            .pack($u32, 8)
            .pack($u16, 1)
            .$entradaIfd
            .pack($u32, 0);
    }

    private function subirJpegComoSupervisor(string $jpegBytes, string $sufijo): array
    {
        $correo = 'exif.'.$sufijo.'@ugb.edu.sv';
        $user = User::create([
            'nombres' => 'Supervisor',
            'apellidos' => $sufijo,
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);

        PersonalAdministrativo::create([
            'user_id' => $user->id,
            'nombres' => 'Supervisor',
            'apellidos' => $sufijo,
            'correo_institucional' => $correo,
            'cargo' => 'Supervisor',
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);

        $token = JwtService::generarToken($user);
        $archivo = UploadedFile::fake()->createWithContent("exif_{$sufijo}.jpg", $jpegBytes);

        $warnings = [];
        $prevHandler = set_error_handler(static function (int $severity, string $message) use (&$warnings): bool {
            if (($severity & error_reporting()) !== 0) {
                $warnings[] = $message;
            }

            return true;
        });

        try {
            $res = $this->withHeaders(['Authorization' => 'Bearer '.$token])
                ->post('/api/perfil/foto', ['foto' => $archivo]);
        } finally {
            if (restore_error_handler() === false && $prevHandler !== null) {
                $this->fail('No se pudo restaurar el manejador de errores.');
            }
        }

        $this->assertSame([], $warnings, 'No deben producirse warnings PHP al procesar EXIF.');

        return ['user' => $user, 'response' => $res];
    }

    private function leerPixelDominanteRojo(string $webpBytes, int $x, int $y): bool
    {
        $gd = imagecreatefromstring($webpBytes);
        $this->assertInstanceOf(\GdImage::class, $gd);
        $rgb = imagecolorat($gd, $x, $y);
        imagedestroy($gd);

        $r = ($rgb >> 16) & 0xFF;
        $g = ($rgb >> 8) & 0xFF;
        $b = $rgb & 0xFF;

        return $r > 150 && $b < 100 && $r > $g;
    }

    public static function proveedorOrientacionesValidas(): array
    {
        return [
            'II_orientacion_1' => ['II', 1, 120, 60, 5, 5],
            'II_orientacion_3' => ['II', 3, 120, 60, 114, 54],
            'II_orientacion_6' => ['II', 6, 60, 120, 54, 5],
            'II_orientacion_8' => ['II', 8, 60, 120, 5, 114],
            'MM_orientacion_1' => ['MM', 1, 120, 60, 5, 5],
            'MM_orientacion_3' => ['MM', 3, 120, 60, 114, 54],
            'MM_orientacion_6' => ['MM', 6, 60, 120, 54, 5],
            'MM_orientacion_8' => ['MM', 8, 60, 120, 5, 114],
        ];
    }

    #[DataProvider('proveedorOrientacionesValidas')]
    public function test_orientacion_exif_valida_se_aplica_segun_endianness(
        string $endian,
        int $orientacion,
        int $anchoEsperado,
        int $altoEsperado,
        int $puntoRojoX,
        int $puntoRojoY
    ): void {
        $jpegBase = $this->crearJpegBase(120, 60);
        $tiff = $this->construirTiffOrientacion($endian, $orientacion);
        $jpeg = $this->insertarSegmentoApp1($jpegBase, "Exif\x00\x00".$tiff);

        $resultado = $this->subirJpegComoSupervisor(
            $jpeg,
            strtolower($endian).'_ori_'.$orientacion
        );

        $resultado['response']
            ->assertStatus(200)
            ->assertJsonPath('ancho', $anchoEsperado)
            ->assertJsonPath('alto', $altoEsperado);

        $foto = FotoPerfil::where('user_id', $resultado['user']->id)->firstOrFail();
        $webpBytes = $foto->extraerContenidoBinario();
        $info = getimagesizefromstring($webpBytes);

        $this->assertIsArray($info);
        $this->assertSame($anchoEsperado, $info[0]);
        $this->assertSame($altoEsperado, $info[1]);
        $this->assertTrue(
            $this->leerPixelDominanteRojo($webpBytes, $puntoRojoX, $puntoRojoY),
            "La orientación {$endian} {$orientacion} debe ubicar el marcador rojo en ({$puntoRojoX}, {$puntoRojoY})."
        );
    }

    public function test_jpeg_sin_exif_se_procesa_sin_rotar(): void
    {
        $jpeg = $this->crearJpegBase(120, 60);

        $resultado = $this->subirJpegComoSupervisor($jpeg, 'sin_exif');
        $resultado['response']
            ->assertStatus(200)
            ->assertJsonPath('ancho', 120)
            ->assertJsonPath('alto', 60);

        $foto = FotoPerfil::where('user_id', $resultado['user']->id)->firstOrFail();
        $this->assertTrue($this->leerPixelDominanteRojo($foto->extraerContenidoBinario(), 5, 5));
    }

    public static function proveedorApp1CorruptoProcesadoSinRotar(): array
    {
        return [
            'app1_truncado_cabecera_tiff' => [
                'truncado_tiff',
                "Exif\x00\x00II*\x00",
            ],
            'app1_truncado_sin_contador_ifd' => [
                'truncado_ifd',
                "Exif\x00\x00II*\x00\x08\x00\x00\x00",
            ],
            'tiff_magic_distinto_de_42' => [
                'bad_magic',
                "Exif\x00\x00II".pack('v', 99).pack('V', 8).pack('v', 1).str_repeat("\x00", 12),
            ],
            'tiff_ifd_offset_fuera_de_rango' => [
                'bad_offset',
                "Exif\x00\x00II".pack('v', 42).pack('V', 99999).pack('v', 1).str_repeat("\x00", 12),
            ],
            'ifd_num_entries_enorme_sin_datos' => [
                'huge_entries',
                "Exif\x00\x00II".pack('v', 42).pack('V', 8).pack('v', 65535)."\x00\x00\x00\x00",
            ],
            'bytes_aleatorios_tras_marcador_exif' => [
                'random_exif',
                "Exif\x00\x00".str_repeat("\xAB\xCD\xEF\x01", 8),
            ],
        ];
    }

    #[DataProvider('proveedorApp1CorruptoProcesadoSinRotar')]
    public function test_datos_exif_corruptos_o_truncados_se_procesan_sin_rotar_ni_fallar(
        string $sufijo,
        string $payloadApp1
    ): void {
        $jpegBase = $this->crearJpegBase(120, 60);
        $jpeg = $this->insertarSegmentoApp1($jpegBase, $payloadApp1);

        $resultado = $this->subirJpegComoSupervisor($jpeg, $sufijo);
        $resultado['response']
            ->assertStatus(200)
            ->assertJsonPath('ancho', 120)
            ->assertJsonPath('alto', 60);

        $foto = FotoPerfil::where('user_id', $resultado['user']->id)->firstOrFail();
        $this->assertTrue($this->leerPixelDominanteRojo($foto->extraerContenidoBinario(), 5, 5));
    }

    public function test_app1_con_longitud_mayor_que_archivo_no_lanza_excepcion_ni_warning(): void
    {
        $jpegBase = $this->crearJpegBase(120, 60);
        // Longitud APP1 declarada (60000) excede el tamaño real del JPEG
        $jpeg = $this->insertarSegmentoApp1($jpegBase, "Exif\x00\x00II*\x00\x08\x00\x00\x00", 60000);

        $resultado = $this->subirJpegComoSupervisor($jpeg, 'len_mayor_archivo');
        $resultado['response']->assertStatus(422);
    }

    public function test_jpeg_con_mas_de_64_segmentos_de_relleno_antes_de_app1_se_procesa_sin_rotar(): void
    {
        $jpegBase = $this->crearJpegBase(120, 60);
        $tiffOri6 = $this->construirTiffOrientacion('II', 6);
        $segmentoApp1 = "\xff\xe1".pack('n', strlen("Exif\x00\x00".$tiffOri6) + 2)."Exif\x00\x00".$tiffOri6;
        // 70 segmentos COM vacíos antes del APP1 exceden MAX_SEGMENTOS_JPEG (64)
        $relleno = str_repeat("\xff\xfe\x00\x02", 70);
        $jpeg = substr($jpegBase, 0, 2).$relleno.$segmentoApp1.substr($jpegBase, 2);

        $resultado = $this->subirJpegComoSupervisor($jpeg, 'mas_de_64_relleno');
        $resultado['response']
            ->assertStatus(200)
            ->assertJsonPath('ancho', 120)
            ->assertJsonPath('alto', 60);

        $foto = FotoPerfil::where('user_id', $resultado['user']->id)->firstOrFail();
        $this->assertTrue($this->leerPixelDominanteRojo($foto->extraerContenidoBinario(), 5, 5));
    }
}
