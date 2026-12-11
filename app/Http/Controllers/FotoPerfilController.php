<?php

namespace App\Http\Controllers;

use App\Models\AsignacionSupervision;
use App\Models\FotoPerfil;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class FotoPerfilController extends Controller
{
    public const MAX_BYTES = 2097152; // 2 MB

    public const MAX_DIMENSION = 512;

    private const MAX_SOURCE_DIMENSION = 8000;

    private const MAX_SOURCE_PIXELS = 25000000;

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

        if (!$request->hasFile('foto')) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Debes seleccionar una imagen JPG, PNG o WEBP de hasta 2 MB.',
            ], 422);
        }

        $archivo = $request->file('foto');
        if ($archivo === null || !$archivo->isValid()) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'La imagen no pudo procesarse o excede el tamaño máximo permitido (2 MB).',
            ], 422);
        }

        $realPath = $archivo->getRealPath();
        $rawBytes = ($realPath !== false && is_readable($realPath)) ? file_get_contents($realPath) : false;
        if (!is_string($rawBytes) || $rawBytes === '') {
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
        if ($mimeReal === null || !in_array($mimeReal, self::MIMES_PERMITIDOS, true)) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Formato no permitido. Solo se aceptan imágenes reales JPG, PNG o WEBP.',
            ], 422);
        }

        $info = @getimagesizefromstring($rawBytes);
        $infoMime = is_array($info) ? strtolower((string) ($info['mime'] ?? '')) : '';
        if ($info === false || !in_array($infoMime, self::MIMES_PERMITIDOS, true)) {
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
        $foto = FotoPerfil::guardarParaUsuario(
            $authUserId,
            'image/webp',
            $procesada['bytes'],
            $procesada['ancho'],
            $procesada['alto'],
            $hash
        );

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

        if (!is_numeric($userId) || (int) $userId <= 0) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Foto de perfil no encontrada.',
            ], 404);
        }

        $targetUserId = (int) $userId;
        if (!$this->puedeVerFoto($request, $authUserId, $targetUserId)) {
            return $this->respuestaNoAutorizado('No tienes permiso para ver la foto de este usuario.');
        }

        $foto = FotoPerfil::where('user_id', $targetUserId)->first();
        if ($foto === null) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'El usuario no tiene foto de perfil.',
            ], 404);
        }

        $etag = '"' . $foto->hash . '"';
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
        if (!function_exists('finfo_open')) {
            $info = @getimagesizefromstring($bytes);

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
        if (!function_exists('imagecreatefromstring') || !function_exists('imagewebp')) {
            return null;
        }

        $src = @imagecreatefromstring($rawBytes);
        if ($src === false) {
            return null;
        }

        try {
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

                ob_start();
                $ok = imagewebp($dst, null, 85);
                $webpBytes = ob_get_clean();

                if (!$ok || !is_string($webpBytes) || $webpBytes === '') {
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
        } finally {
            imagedestroy($src);
        }
    }

    private function aplicarOrientacionExifJpeg(\GdImage $imagen, string $rawBytes): \GdImage
    {
        if (!function_exists('exif_read_data')) {
            return $imagen;
        }

        $stream = @fopen('php://memory', 'r+b');
        if ($stream === false) {
            return $imagen;
        }

        $orientacion = null;
        try {
            fwrite($stream, $rawBytes);
            rewind($stream);
            $exif = @exif_read_data($stream);
            if (is_array($exif) && isset($exif['Orientation'])) {
                $orientacion = (int) $exif['Orientation'];
            }
        } finally {
            fclose($stream);
        }

        $angulo = match ($orientacion) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angulo === 0) {
            return $imagen;
        }

        $rotada = @imagerotate($imagen, $angulo, 0);
        if ($rotada instanceof \GdImage) {
            imagedestroy($imagen);

            return $rotada;
        }

        return $imagen;
    }
}
