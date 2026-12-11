<?php

namespace App\Services;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use App\Models\User;
use DomainException;
use ErrorException;
use InvalidArgumentException;
use PDOException;
use Psr\SimpleCache\InvalidArgumentException as CacheInvalidArgumentException;
use UnexpectedValueException;

class JwtService
{
    /**
     * Obtener la clave secreta para la firma desde config('app.key').
     */
    private static function obtenerSecretKey(): string
    {
        $secret = config('jwt.secret');
        if (!is_string($secret) || trim($secret) === '') {
            throw new \RuntimeException('La variable de entorno JWT_SECRET no está configurada.');
        }

        if (str_starts_with($secret, 'base64:')) {
            $decoded = base64_decode(substr($secret, 7), true);
            if ($decoded === false) {
                throw new \RuntimeException('JWT_SECRET tiene un formato base64 inválido.');
            }
            $secret = $decoded;
        }

        if (strlen($secret) < 32) {
            throw new \RuntimeException('JWT_SECRET debe tener al menos 32 bytes.');
        }

        return $secret;
    }

    /**
     * Generar un token JWT firmado para un usuario.
     * 
     * @param User $user
     * @param int|null $ttlSegundos Tiempo de vida en segundos (por defecto 24h = 86400s)
     * @return string
     */
    public static function generarToken(User $user, ?int $ttlSegundos = null): string
    {
        $ttl = $ttlSegundos ?? (int) config('jwt.ttl', 86400);
        $ahora = now()->timestamp;

        $payload = [
            'iss' => config('app.url', 'http://localhost'),
            'jti' => (string) Str::uuid(),
            'iat' => $ahora,
            'nbf' => $ahora,
            'exp' => $ahora + $ttl,
            'sub' => $user->id,
            'user' => [
                'id' => $user->id,
                'nombres' => $user->nombres,
                'apellidos' => $user->apellidos,
                'correo' => $user->correo_institucional,
                'rol' => $user->rol,
            ]
        ];

        return JWT::encode($payload, self::obtenerSecretKey(), 'HS256');
    }

    /**
     * Decodificar y validar un token JWT.
     *
     * @param string $token
     * @return object|null Devuelve el payload si es válido, o null si expiró / no es válido o está revocado.
     */
    public static function validarToken(string $token): ?object
    {
        if (self::esTokenRevocado($token)) {
            return null;
        }

        try {
            return JWT::decode($token, new Key(self::obtenerSecretKey(), 'HS256'));
        } catch (UnexpectedValueException | DomainException | InvalidArgumentException $e) {
            // UnexpectedValueException cubre ExpiredException, SignatureInvalidException y BeforeValidException
            return null;
        }
    }

    /**
     * Destruir e invalidar un token JWT agregándolo a la lista negra en Cache.
     *
     * @param string $token
     * @return bool
     */
    public static function invalidarToken(string $token): bool
    {
        if (empty($token)) {
            return false;
        }

        $payload = self::validarToken($token);
        if ($payload !== null && isset($payload->exp)) {
            $ttlRestante = max(60, (int) $payload->exp - now()->timestamp);
        } else {
            // Token expirado o no decodificable: mantenerlo en lista negra 1 hora (3600 s)
            $ttlRestante = 3600;
        }

        // Agregar el hash del token a la lista negra por la duración restante de su validez
        $tokenHash = hash('sha256', $token);
        try {
            return Cache::put('jwt_blacklist:' . $tokenHash, true, $ttlRestante);
        } catch (CacheInvalidArgumentException | QueryException | PDOException | ErrorException $e) {
            Log::error('No se pudo agregar el token JWT a la lista negra en cache.', [
                'exception' => get_class($e),
            ]);
            return false;
        }
    }

    /**
     * Comprobar si el token está presente en la lista negra.
     *
     * @param string $token
     * @return bool
     */
    public static function esTokenRevocado(string $token): bool
    {
        if (empty($token)) {
            return true;
        }
        return Cache::has('jwt_blacklist:' . hash('sha256', $token));
    }
}
