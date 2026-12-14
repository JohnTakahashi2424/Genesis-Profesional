<?php

namespace App\Http\Controllers;

use App\Models\AsignacionSupervision;
use App\Models\FotoPerfil;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

class FotoPerfilController extends Controller
{
    public const MAX_BYTES = 2097152; // 2 MB

    public const MAX_DIMENSION = 512;

    private const MAX_SOURCE_DIMENSION = 8000;

    private const MAX_SOURCE_PIXELS = 25000000;

    private const MAX_SEGMENTOS_JPEG = 64;

    private const MAX_ENTRADAS_IFD = 256;

    private const MIMES_PERMITIDOS = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    /**
     * Sube o reemplaza la foto de perfil del usuario autenticado (siempre desde JWT).
     * POST /api/perfil/foto
     */
    public function store(Request $request): JsonResponse
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        if (! $request->hasFile('foto')) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Debes seleccionar una imagen JPG, PNG o WEBP de hasta 2 MB.',
            ], 422);
        }

        $archivo = $request->file('foto');
        if ($archivo === null || ! $archivo->isValid()) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'La imagen no pudo procesarse o excede el tamaño máximo permitido (2 MB).',
            ], 422);
        }

        $realPath = $archivo->getRealPath();
        $rawBytes = ($realPath !== false && is_readable($realPath)) ? file_get_contents($realPath) : false;
        if (! is_string($rawBytes) || $rawBytes === '') {
            return response()->json([
                'exito' => false,
                'mensaje' => 'El archivo recibido está vacío o no es legible.',
            ], 422);
        }

        if (strlen($rawBytes) > self::MAX_BYTES) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'La imagen supera el tamaño máximo permitido de 2 MB.',
            ], 422);
        }

        if ($this->pareceSvg($rawBytes)) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Las imágenes SVG no están permitidas por seguridad.',
            ], 422);
        }

        $mimeReal = $this->detectarMimeReal($rawBytes);
        if ($mimeReal === null || ! in_array($mimeReal, self::MIMES_PERMITIDOS, true)) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Formato no permitido. Solo se aceptan imágenes reales JPG, PNG o WEBP.',
            ], 422);
        }

        $info = $this->invocarSinWarnings(static fn () => getimagesizefromstring($rawBytes));
        $infoMime = is_array($info) ? strtolower((string) ($info['mime'] ?? '')) : '';
        if ($info === false || ! in_array($infoMime, self::MIMES_PERMITIDOS, true)) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'El contenido del archivo no corresponde a una imagen válida.',
            ], 422);
        }

        $srcW = (int) ($info[0] ?? 0);
        $srcH = (int) ($info[1] ?? 0);
        if (
            $srcW <= 0
            || $srcH <= 0
            || $srcW > self::MAX_SOURCE_DIMENSION
            || $srcH > self::MAX_SOURCE_DIMENSION
            || ($srcW * $srcH) > self::MAX_SOURCE_PIXELS
        ) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Las dimensiones de la imagen exceden el límite seguro.',
            ], 422);
        }

        $procesada = $this->reprocesarSinExifComoWebp($rawBytes, $infoMime);
        if ($procesada === null) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'No se pudo decodificar ni optimizar la imagen enviada.',
            ], 422);
        }

        $hash = hash('sha256', $procesada['bytes']);

        try {
            $foto = FotoPerfil::guardarParaUsuario(
                $authUserId,
                'image/webp',
                $procesada['bytes'],
                $procesada['ancho'],
                $procesada['alto'],
                $hash
            );
        } catch (\Throwable $e) {
            Log::warning('No se pudo guardar la foto de perfil en base de datos.', [
                'user_id' => $authUserId,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'exito' => false,
                'mensaje' => 'No se pudo guardar la foto de perfil.',
            ], 500);
        }

        return response()->json([
            'exito' => true,
            'mensaje' => 'Foto de perfil actualizada correctamente.',
            'foto_url' => $foto->urlVersionada(),
            'tamano' => $foto->tamano,
            'ancho' => $foto->ancho,
            'alto' => $foto->alto,
        ]);
    }

    /**
     * Elimina la foto de perfil del usuario autenticado (siempre desde JWT).
     * DELETE /api/perfil/foto
     */
    public function destroy(Request $request): JsonResponse
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        FotoPerfil::where('user_id', $authUserId)->delete();

        return response()->json([
            'exito' => true,
            'mensaje' => 'Foto de perfil eliminada correctamente.',
            'foto_url' => null,
        ]);
    }

    /**
     * Sirve la foto de perfil binaria con control estricto de acceso y caché privada.
     * GET /api/perfil/foto/{userId}
     */
    public function show(Request $request, $userId): Response|JsonResponse
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        if (! is_numeric($userId) || (int) $userId <= 0) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Foto de perfil no encontrada.',
            ], 404);
        }

        $targetUserId = (int) $userId;
        if (! $this->puedeVerFoto($request, $authUserId, $targetUserId)) {
            return $this->respuestaNoAutorizado('No tienes permiso para ver la foto de este usuario.');
        }

        $foto = FotoPerfil::where('user_id', $targetUserId)->first();
        if ($foto === null) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'El usuario no tiene foto de perfil.',
            ], 404);
        }

        $etag = '"'.$foto->hash.'"';
        if (trim((string) $request->header('If-None-Match', '')) === $etag) {
            return response('', 304, [
                'Cache-Control' => 'private, max-age=86400',
                'ETag' => $etag,
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        $bytes = $foto->extraerContenidoBinario();
        if ($bytes === '') {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Contenido de foto no disponible.',
            ], 404);
        }

        return response($bytes, 200, [
            'Content-Type' => $foto->mime,
            'Content-Length' => (string) strlen($bytes),
            'Cache-Control' => 'private, max-age=86400',
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function puedeVerFoto(Request $request, int $authUserId, int $targetUserId): bool
    {
        if ($authUserId === $targetUserId || $this->esAdminOVicedecano($request)) {
            return true;
        }

        // Un supervisor asignado activamente puede ver la foto de su pasante
        if ($this->esSupervisor($request)) {
            return $this->puedeSupervisarUsuario($request, $targetUserId);
        }

        // Un pasante asignado activamente puede ver la foto de su supervisor actual
        return AsignacionSupervision::query()
            ->join('pasantes', 'pasantes.id', '=', 'asignaciones_supervision.pasante_id')
            ->where('pasantes.user_id', $authUserId)
            ->where('asignaciones_supervision.supervisor_id', $targetUserId)
            ->where('asignaciones_supervision.estado', 'activa')
            ->exists();
    }

    private function pareceSvg(string $bytes): bool
    {
        $cabecera = strtolower(substr(ltrim($bytes), 0, 512));

        return str_contains($cabecera, '<svg')
            || str_contains($cabecera, 'image/svg')
            || (str_starts_with($cabecera, '<?xml') && str_contains(strtolower(substr($bytes, 0, 1024)), '<svg'));
    }

    private function detectarMimeReal(string $bytes): ?string
    {
        if (! function_exists('finfo_open')) {
            $info = $this->invocarSinWarnings(static fn () => getimagesizefromstring($bytes));

            return is_array($info) ? strtolower((string) ($info['mime'] ?? '')) : null;
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo === false) {
            return null;
        }

        try {
            $mime = finfo_buffer($finfo, $bytes);

            return is_string($mime) ? strtolower(trim($mime)) : null;
        } finally {
            finfo_close($finfo);
        }
    }

    /**
     * Decodifica, corrige orientación EXIF si aplica, redimensiona a máx 512 px
     * y re-codifica a WEBP para eliminar metadatos EXIF/IPTC/XMP.
     *
     * @return array{bytes: string, ancho: int, alto: int}|null
     */
    private function reprocesarSinExifComoWebp(string $rawBytes, string $infoMime): ?array
    {
        if (! function_exists('imagecreatefromstring') || ! function_exists('imagewebp')) {
            Log::warning('Extensión GD o soporte WebP no disponible para foto de perfil.', [
                'mime' => $infoMime,
                'tiene_imagecreatefromstring' => function_exists('imagecreatefromstring'),
                'tiene_imagewebp' => function_exists('imagewebp'),
            ]);

            return null;
        }

        try {
            $src = $this->decodificarImagenGd($rawBytes, $infoMime);
            if ($src === null) {
                return null;
            }

            try {
                return $this->redimensionarYCodificarWebp($src, $rawBytes, $infoMime);
            } finally {
                imagedestroy($src);
            }
        } catch (\Throwable $e) {
            Log::warning('Excepción al decodificar u optimizar foto de perfil.', [
                'mime' => $infoMime,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    private function decodificarImagenGd(string $rawBytes, string $infoMime): ?\GdImage
    {
        $warning = null;
        $src = $this->invocarSinWarnings(static fn () => imagecreatefromstring($rawBytes), $warning);
        if (! $src instanceof \GdImage) {
            Log::warning('GD no pudo decodificar la foto de perfil.', [
                'mime' => $infoMime,
                'tamano' => strlen($rawBytes),
                'error' => $warning ?? 'imagecreatefromstring devolvió false',
            ]);

            return null;
        }

        return $src;
    }

    /**
     * @return array{bytes: string, ancho: int, alto: int}|null
     */
    private function redimensionarYCodificarWebp(\GdImage $src, string $rawBytes, string $infoMime): ?array
    {
        if ($infoMime === 'image/jpeg') {
            $src = $this->aplicarOrientacionExifJpeg($src, $rawBytes);
        }

        $srcW = imagesx($src);
        $srcH = imagesy($src);
        if ($srcW <= 0 || $srcH <= 0) {
            return null;
        }

        $ladoMax = max($srcW, $srcH);
        if ($ladoMax > self::MAX_DIMENSION) {
            $escala = self::MAX_DIMENSION / $ladoMax;
            $dstW = max(1, (int) round($srcW * $escala));
            $dstH = max(1, (int) round($srcH * $escala));
        } else {
            $dstW = $srcW;
            $dstH = $srcH;
        }

        $dst = imagecreatetruecolor($dstW, $dstH);
        if ($dst === false) {
            return null;
        }

        try {
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            $transparente = imagecolorallocatealpha($dst, 0, 0, 0, 127);
            imagefilledrectangle($dst, 0, 0, $dstW, $dstH, $transparente);
            imagealphablending($dst, true);

            imagecopyresampled($dst, $src, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

            imagealphablending($dst, false);
            imagesavealpha($dst, true);

            $warning = null;
            ob_start();
            $ok = $this->invocarSinWarnings(static fn () => imagewebp($dst, null, 85), $warning);
            $webpBytes = ob_get_clean();

            if (! $ok || ! is_string($webpBytes) || $webpBytes === '') {
                Log::warning('GD no pudo codificar la foto de perfil a WebP.', [
                    'mime' => $infoMime,
                    'ancho' => $dstW,
                    'alto' => $dstH,
                    'error' => $warning ?? 'imagewebp devolvió false o cadena vacía',
                ]);

                return null;
            }

            return [
                'bytes' => $webpBytes,
                'ancho' => $dstW,
                'alto' => $dstH,
            ];
        } finally {
            imagedestroy($dst);
        }
    }

    private function aplicarOrientacionExifJpeg(\GdImage $imagen, string $rawBytes): \GdImage
    {
        $orientacion = $this->leerOrientacionExifJpeg($rawBytes);

        $angulo = match ($orientacion) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angulo === 0) {
            return $imagen;
        }

        $rotada = $this->invocarSinWarnings(static fn () => imagerotate($imagen, $angulo, 0));
        if ($rotada instanceof \GdImage) {
            imagedestroy($imagen);

            return $rotada;
        }

        return $imagen;
    }

    /**
     * Lee el tag EXIF Orientation (0x0112) directamente desde los bytes JPEG APP1
     * sin crear flujos temporales ni depender de allow_url_fopen.
     */
    private function leerOrientacionExifJpeg(string $rawBytes): ?int
    {
        if (strlen($rawBytes) < 4 || substr($rawBytes, 0, 2) !== "\xff\xd8") {
            return null;
        }

        $tiff = $this->localizarSegmentoApp1Exif($rawBytes);
        if ($tiff === null) {
            return null;
        }

        return $this->leerOrientacionEnTiff($tiff);
    }

    private function localizarSegmentoApp1Exif(string $rawBytes): ?string
    {
        $len = strlen($rawBytes);
        $pos = 2;

        for ($i = 0; $i < self::MAX_SEGMENTOS_JPEG; $i++) {
            if ($pos + 4 > $len || $rawBytes[$pos] !== "\xff") {
                return null;
            }

            $marker = ord($rawBytes[$pos + 1]);
            if ($marker === 0xFF) {
                $pos++;
            } else {
                [$terminar, $pos, $tiff] = $this->procesarSegmentoJpeg($rawBytes, $pos + 2, $len, $marker);
                if ($tiff !== null || $terminar === true) {
                    return $tiff;
                }
            }
        }

        return null;
    }

    private function procesarSegmentoJpeg(string $rawBytes, int $pos, int $len, int $marker): array
    {
        if (in_array($marker, [0xD9, 0xDA], true)) {
            return [true, $pos, null];
        }
        if ($this->esMarcadorJpegSinLongitud($marker)) {
            return [false, $pos, null];
        }

        $segLen = $this->leerLongitudSegmentoJpeg($rawBytes, $pos, $len);
        if ($segLen === 0) {
            return [true, $pos, null];
        }
        if ($this->esSegmentoApp1Exif($marker, $rawBytes, $pos, $segLen)) {
            return [true, $pos, substr($rawBytes, $pos + 8, $segLen - 8)];
        }

        return [false, $pos + $segLen, null];
    }

    private function esMarcadorJpegSinLongitud(int $marker): bool
    {
        return $marker === 0x00 || $marker === 0x01 || ($marker >= 0xD0 && $marker <= 0xD7);
    }

    private function leerLongitudSegmentoJpeg(string $rawBytes, int $pos, int $len): int
    {
        $seg = unpack('nlen', substr($rawBytes, $pos, 2));
        if (! is_array($seg)) {
            return 0;
        }
        $segLen = (int) ($seg['len'] ?? 0);
        if ($segLen < 2 || ($pos + $segLen) > $len) {
            return 0;
        }

        return $segLen;
    }

    private function esSegmentoApp1Exif(int $marker, string $rawBytes, int $pos, int $segLen): bool
    {
        return $marker === 0xE1 && $segLen >= 16 && substr($rawBytes, $pos + 2, 6) === "Exif\x00\x00";
    }

    private function leerOrientacionEnTiff(string $tiff): ?int
    {
        $cabecera = $this->parsearCabeceraTiff($tiff);
        if ($cabecera === null) {
            return null;
        }

        $u16 = $cabecera['u16'];
        $ifdOffset = $cabecera['ifdOffset'];
        $numEntries = $cabecera['numEntries'];
        $tiffLen = $cabecera['tiffLen'];

        for ($i = 0; $i < self::MAX_ENTRADAS_IFD; $i++) {
            $entryPos = $ifdOffset + 2 + ($i * 12);
            if ($i >= $numEntries || $entryPos + 12 > $tiffLen) {
                return null;
            }
            $orientacion = $this->leerOrientacionEnEntradaIfd($tiff, $entryPos, $u16);
            if ($orientacion !== null) {
                return $orientacion;
            }
        }

        return null;
    }

    private function parsearCabeceraTiff(string $tiff): ?array
    {
        $tiffLen = strlen($tiff);
        if ($tiffLen < 8) {
            return null;
        }
        $endian = substr($tiff, 0, 2);
        $formatos = ['II' => ['v', 'V'], 'MM' => ['n', 'N']];
        if (! isset($formatos[$endian])) {
            return null;
        }
        [$u16, $u32] = $formatos[$endian];
        $magic = unpack($u16.'m', substr($tiff, 2, 2));
        if (! is_array($magic) || (int) ($magic['m'] ?? 0) !== 42) {
            return null;
        }
        $ifd0 = unpack($u32.'off', substr($tiff, 4, 4));
        $ifdOffset = is_array($ifd0) ? (int) ($ifd0['off'] ?? 0) : 0;
        if ($ifdOffset < 8 || $ifdOffset + 2 > $tiffLen) {
            return null;
        }
        $cnt = unpack($u16.'c', substr($tiff, $ifdOffset, 2));
        if (! is_array($cnt)) {
            return null;
        }

        return [
            'u16' => $u16,
            'ifdOffset' => $ifdOffset,
            'numEntries' => (int) ($cnt['c'] ?? 0),
            'tiffLen' => $tiffLen,
        ];
    }

    private function leerOrientacionEnEntradaIfd(string $tiff, int $entryPos, string $u16): ?int
    {
        $tagArr = unpack($u16.'tag', substr($tiff, $entryPos, 2));
        if (! is_array($tagArr) || (int) ($tagArr['tag'] ?? 0) !== 0x0112) {
            return null;
        }

        $valArr = unpack($u16.'val', substr($tiff, $entryPos + 8, 2));
        if (! is_array($valArr)) {
            return null;
        }

        return (int) ($valArr['val'] ?? 0);
    }

    private function invocarSinWarnings(callable $operacion, ?string &$ultimoWarning = null): mixed
    {
        $ultimoWarning = null;
        $prevHandler = set_error_handler(
            static function (int $severity, string $message) use (&$ultimoWarning): bool {
                $ultimoWarning = $message;

                return ($severity & error_reporting()) !== 0 || $message === '';
            }
        );
        try {
            return $operacion();
        } finally {
            if (restore_error_handler() === false && $prevHandler !== null) {
                Log::warning('No se pudo restaurar el manejador de errores previo en FotoPerfilController.');
            }
        }
    }
}
