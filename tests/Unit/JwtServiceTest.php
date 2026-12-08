<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\JwtService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use PDOException;
use Tests\TestCase;

class JwtServiceTest extends TestCase
{
    private function crearUsuarioFicticio(): User
    {
        $user = new User([
            'nombres' => 'Ana',
            'apellidos' => 'Lopez',
            'correo_institucional' => 'ana.lopez@ugb.edu.sv',
            'rol' => 'estudiante',
        ]);
        $user->id = 42;

        return $user;
    }

    public function test_token_valido_decodifica_payload_correctamente(): void
    {
        $user = $this->crearUsuarioFicticio();
        $token = JwtService::generarToken($user, 120);

        $payload = JwtService::validarToken($token);

        $this->assertNotNull($payload);
        $this->assertSame(42, $payload->sub);
        $this->assertSame('ana.lopez@ugb.edu.sv', $payload->user->correo);
    }

    public function test_token_expirado_retorna_null(): void
    {
        $user = $this->crearUsuarioFicticio();
        $token = JwtService::generarToken($user, -30);

        $this->assertNull(JwtService::validarToken($token));
    }

    public function test_token_manipulado_retorna_null(): void
    {
        $user = $this->crearUsuarioFicticio();
        $token = JwtService::generarToken($user, 120);
        $partes = explode('.', $token);
        $partes[2] = strrev($partes[2]);

        $this->assertNull(JwtService::validarToken(implode('.', $partes)));
    }

    public function test_token_malformado_retorna_null(): void
    {
        $this->assertNull(JwtService::validarToken('no-es-un-jwt'));
        $this->assertNull(JwtService::validarToken('a.b'));
        $this->assertNull(JwtService::validarToken(''));
    }

    public function test_invalidar_token_con_cache_operativa_revoca_el_token(): void
    {
        $user = $this->crearUsuarioFicticio();
        $token = JwtService::generarToken($user, 120);

        $this->assertFalse(JwtService::esTokenRevocado($token));
        $this->assertTrue(JwtService::invalidarToken($token));
        $this->assertTrue(JwtService::esTokenRevocado($token));
        $this->assertNull(JwtService::validarToken($token));
    }

    public function test_invalidar_token_no_decodificable_usa_ttl_3600_segundos(): void
    {
        $user = $this->crearUsuarioFicticio();
        $tokenExpirado = JwtService::generarToken($user, -30);

        Cache::shouldReceive('has')
            ->once()
            ->andReturn(false);

        Cache::shouldReceive('put')
            ->once()
            ->withArgs(function (string $key, $value, int $ttl) use ($tokenExpirado): bool {
                return $key === 'jwt_blacklist:' . hash('sha256', $tokenExpirado)
                    && $value === true
                    && $ttl === 3600;
            })
            ->andReturn(true);

        $this->assertTrue(JwtService::invalidarToken($tokenExpirado));
    }

    public function test_invalidar_token_cuando_cache_lanza_excepcion_registra_error_y_retorna_false(): void
    {
        $user = $this->crearUsuarioFicticio();
        $token = JwtService::generarToken($user, 120);

        Cache::shouldReceive('has')
            ->once()
            ->andReturn(false);

        Cache::shouldReceive('put')
            ->once()
            ->andThrow(new QueryException('pgsql', 'insert into cache', [], new PDOException('Cache no disponible')));

        Log::shouldReceive('error')
            ->once()
            ->withArgs(function (string $message, array $context) use ($token): bool {
                return str_contains($message, 'lista negra')
                    && ($context['exception'] ?? null) === QueryException::class
                    && !str_contains(json_encode($context), $token);
            });

        $this->assertFalse(JwtService::invalidarToken($token));
    }

    public function test_falla_si_falta_jwt_secret(): void
    {
        config(['jwt.secret' => '']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('JWT_SECRET');

        JwtService::generarToken($this->crearUsuarioFicticio());
    }

    public function test_falla_si_jwt_secret_tiene_menos_de_32_bytes(): void
    {
        config(['jwt.secret' => 'clave-corta-123']); //gitleaks:allow

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('32 bytes');

        JwtService::generarToken($this->crearUsuarioFicticio());
    }

    public function test_acepta_jwt_secret_en_formato_base64_valido(): void
    {
        config(['jwt.secret' => 'base64:' . base64_encode(str_repeat('a', 32))]);

        $user = $this->crearUsuarioFicticio();
        $token = JwtService::generarToken($user, 120);

        Cache::shouldReceive('has')->once()->andReturn(false);
        $payload = JwtService::validarToken($token);

        $this->assertNotNull($payload);
        $this->assertSame($user->id, $payload->sub);
    }

    public function test_validar_token_falla_si_falta_jwt_secret(): void
    {
        $token = JwtService::generarToken($this->crearUsuarioFicticio(), 120);
        config(['jwt.secret' => null]);

        Cache::shouldReceive('has')->once()->andReturn(false);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('JWT_SECRET');

        JwtService::validarToken($token);
    }
}
