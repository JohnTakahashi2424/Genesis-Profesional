<?php

namespace Tests\Feature;

use App\Mail\CodigoRecuperacionMail;
use App\Models\CodigoRecuperacion;
use App\Models\Estudiante;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class BloqueB2CorreoTest extends TestCase
{
    use RefreshDatabase;

    private function crearEstudianteUsuario(string $prefijo): User
    {
        $codigo = 'SM' . $prefijo . random_int(1000, 9999);
        $correo = strtolower($codigo) . '@ugb.edu.sv';

        Estudiante::create([
            'codigo_estudiante' => $codigo,
            'nombres' => 'Alumno',
            'apellidos' => 'Prueba',
            'correo_principal' => $correo,
            'correo_secundario' => $correo,
            'es_estudiante_activo' => true,
            'carrera' => 'Sistemas',
        ]);

        return User::create([
            'nombres' => 'Alumno',
            'apellidos' => 'Prueba',
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);
    }

    public function test_recuperacion_codigo_hasheado_vigencia_90s_consumo_unico_y_nuevo_token(): void
    {
        Mail::fake();
        Cache::flush();

        $userA = $this->crearEstudianteUsuario('R2A');
        $userB = $this->crearEstudianteUsuario('R2B');

        $respEnvio = $this->postJson('/api/auth/enviar-codigo', ['correo' => $userA->correo_institucional]);
        $respEnvio->assertStatus(200)
            ->assertJsonPath('tiempo_expiracion_segundos', 90)
            ->assertJsonMissingPath('codigo');

        $codigoPlano = null;
        Mail::assertSent(CodigoRecuperacionMail::class, function (CodigoRecuperacionMail $m) use (&$codigoPlano) {
            $codigoPlano = $m->codigo;
            return true;
        });
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', (string) $codigoPlano);

        $fila = CodigoRecuperacion::where('correo', $userA->correo_institucional)
            ->where('proposito', 'recuperacion')
            ->firstOrFail();
        $this->assertNotEquals($codigoPlano, $fila->codigo);
        $this->assertTrue(Hash::check($codigoPlano, $fila->codigo));

        // Código de otro correo -> 422
        $genB = CodigoRecuperacion::generarParaCorreo($userB->correo_institucional, 'recuperacion');
        $this->postJson('/api/auth/verificar-codigo', [
            'correo' => $userA->correo_institucional,
            'codigo' => $genB['codigo_plano'],
        ])->assertStatus(422);

        // Código vencido a los 91 segundos -> 422
        $this->travel(91)->seconds();
        $this->postJson('/api/auth/verificar-codigo', [
            'correo' => $userA->correo_institucional,
            'codigo' => $codigoPlano,
        ])->assertStatus(422);
        $this->travelBack();

        // Código vigente a los 89 segundos -> 200 y recuperar devuelve nuevo token funcional
        $genVigente = CodigoRecuperacion::generarParaCorreo($userA->correo_institucional, 'recuperacion');
        $this->travel(-10)->seconds();
        $tokenViejo = JwtService::generarToken($userA);
        $this->travelBack();

        $this->travel(89)->seconds();
        $this->postJson('/api/auth/verificar-codigo', [
            'correo' => $userA->correo_institucional,
            'codigo' => $genVigente['codigo_plano'],
        ])->assertStatus(200)->assertJsonPath('valido', true);
        $this->travelBack();

        $rec = $this->postJson('/api/auth/recuperar', [
            'correo' => $userA->correo_institucional,
            'codigo' => $genVigente['codigo_plano'],
            'contrasena' => 'NuevaClaveDemo123#',
            'contrasena_confirmation' => 'NuevaClaveDemo123#',
        ]);
        $rec->assertStatus(200)->assertJsonStructure(['token']);

        $userA->refresh();
        $this->assertNotNull($userA->password_cambiada_at);

        // Token anterior rechazado tras cambio de contraseña
        $this->withHeader('Authorization', 'Bearer ' . $tokenViejo)
            ->getJson('/api/pasante/estado')
            ->assertStatus(401)
            ->assertJsonPath('codigo', 'SESION_EXPIRADA_PASSWORD');

        // Token nuevo emitido al recuperar sí opera
        $this->withHeader('Authorization', 'Bearer ' . $rec->json('token'))
            ->getJson('/api/pasante/estado')
            ->assertStatus(200);

        // Código ya consumido rechazado
        $this->postJson('/api/auth/recuperar', [
            'correo' => $userA->correo_institucional,
            'codigo' => $genVigente['codigo_plano'],
            'contrasena' => 'OtraClaveDemo123#',
            'contrasena_confirmation' => 'OtraClaveDemo123#',
        ])->assertStatus(422);
    }

    public function test_quinto_intento_fallido_en_recuperacion_persiste_y_bloquea_codigo(): void
    {
        $user = $this->crearEstudianteUsuario('R2I');
        $gen = CodigoRecuperacion::generarParaCorreo($user->correo_institucional, 'recuperacion');

        for ($i = 1; $i <= 5; $i++) {
            $this->postJson('/api/auth/verificar-codigo', [
                'correo' => $user->correo_institucional,
                'codigo' => '000000',
            ])->assertStatus(422);

            $registro = CodigoRecuperacion::findOrFail($gen['registro']->id);
            $this->assertSame($i, (int) $registro->intentos);
        }

        $registroAgotado = CodigoRecuperacion::findOrFail($gen['registro']->id);
        $this->assertTrue($registroAgotado->utilizado);

        $this->postJson('/api/auth/recuperar', [
            'correo' => $user->correo_institucional,
            'codigo' => $gen['codigo_plano'],
            'contrasena' => 'NuevaClave123#',
            'contrasena_confirmation' => 'NuevaClave123#',
        ])->assertStatus(422);
    }

    public function test_limites_separados_por_correo_sin_importar_ip_y_por_ip_universitaria(): void
    {
        Mail::fake();
        Cache::flush();

        $u1 = $this->crearEstudianteUsuario('R2L1');
        $u2 = $this->crearEstudianteUsuario('R2L2');

        // 1 envío por minuto por correo en recuperación sin importar cambio de IP
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.10'])
            ->postJson('/api/auth/enviar-codigo', ['correo' => $u1->correo_institucional])
            ->assertStatus(200);

        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.11'])
            ->postJson('/api/auth/enviar-codigo', ['correo' => $u1->correo_institucional])
            ->assertStatus(429);

        // Otro correo distinto desde la misma IP sí puede solicitar código
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.10'])
            ->postJson('/api/auth/enviar-codigo', ['correo' => $u2->correo_institucional])
            ->assertStatus(200);

        // Límite 5 por hora por correo
        for ($i = 2; $i <= 5; $i++) {
            $this->travel(2)->minutes();
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.1.$i"])
                ->postJson('/api/auth/enviar-codigo', ['correo' => $u1->correo_institucional])
                ->assertStatus(200);
        }

        $this->travel(2)->minutes();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.1.99'])
            ->postJson('/api/auth/enviar-codigo', ['correo' => $u1->correo_institucional])
            ->assertStatus(429);

        // Límite 10 por día por correo
        for ($j = 6; $j <= 10; $j++) {
            $this->travel(65)->minutes();
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.2.$j"])
                ->postJson('/api/auth/enviar-codigo', ['correo' => $u1->correo_institucional])
                ->assertStatus(200);
        }

        $this->travel(65)->minutes();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.2.99'])
            ->postJson('/api/auth/enviar-codigo', ['correo' => $u1->correo_institucional])
            ->assertStatus(429);

        $this->travelBack();

        // Límite separado en verificar-correo (10/min por correo vs 60/min por IP)
        $codA = 'SMR2V1' . random_int(100, 999);
        $codB = 'SMR2V2' . random_int(100, 999);
        foreach ([$codA, $codB] as $cod) {
            Estudiante::create([
                'codigo_estudiante' => $cod,
                'nombres' => 'V',
                'apellidos' => 'T',
                'correo_principal' => strtolower($cod) . '@ugb.edu.sv',
                'correo_secundario' => strtolower($cod) . '@ugb.edu.sv',
                'es_estudiante_activo' => true,
            ]);
        }

        for ($k = 1; $k <= 10; $k++) {
            $this->withServerVariables(['REMOTE_ADDR' => '190.10.20.30'])
                ->postJson('/api/auth/verificar-correo', ['correo' => strtolower($codA) . '@ugb.edu.sv'])
                ->assertStatus(200);
        }
        $this->withServerVariables(['REMOTE_ADDR' => '190.10.20.30'])
            ->postJson('/api/auth/verificar-correo', ['correo' => strtolower($codA) . '@ugb.edu.sv'])
            ->assertStatus(429);
        $this->withServerVariables(['REMOTE_ADDR' => '190.10.20.30'])
            ->postJson('/api/auth/verificar-correo', ['correo' => strtolower($codB) . '@ugb.edu.sv'])
            ->assertStatus(200);
    }

    public function test_entorno_local_escribe_correo_de_recuperacion_en_log_con_texto_main(): void
    {
        Mail::fake();
        $this->app->detectEnvironment(static fn (): string => 'local');

        $u = $this->crearEstudianteUsuario('R2LOG');
        $res = $this->postJson('/api/auth/enviar-codigo', ['correo' => $u->correo_institucional]);

        $res->assertStatus(200)
            ->assertJsonPath('tiempo_expiracion_segundos', 90)
            ->assertJsonMissingPath('codigo');

        $html = view('emails.codigo_recuperacion', [
            'codigo' => '123456',
            'nombres' => 'Prueba',
        ])->render();
        $this->assertStringContainsString('1 minuto y 30 segundos', $html);
    }

    public function test_login_tiene_limites_separados_por_correo_y_por_ip(): void
    {
        Cache::flush();

        $correo = 'victima.login@ugb.edu.sv';
        Estudiante::create([
            'codigo_estudiante' => 'victima.login',
            'nombres' => 'Victima',
            'apellidos' => 'Login',
            'correo_principal' => $correo,
            'correo_secundario' => $correo,
            'es_estudiante_activo' => true,
        ]);
        User::create([
            'nombres' => 'Victima',
            'apellidos' => 'Login',
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveCorrecta123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        for ($i = 1; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.10.1.$i"])
                ->postJson('/api/auth/login', [
                    'correo' => $correo,
                    'contrasena' => 'ClaveErronea123#',
                ])->assertStatus(401);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '10.10.1.99'])
            ->postJson('/api/auth/login', [
                'correo' => $correo,
                'contrasena' => 'ClaveErronea123#',
            ])->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => '10.10.1.1'])
            ->postJson('/api/auth/login', [
                'correo' => 'otro.login@ugb.edu.sv',
                'contrasena' => 'ClaveErronea123#',
            ])->assertStatus(404);

        for ($j = 1; $j <= 30; $j++) {
            $this->withServerVariables(['REMOTE_ADDR' => '190.20.30.40'])
                ->postJson('/api/auth/login', [
                    'correo' => "ip.login.{$j}@ugb.edu.sv",
                    'contrasena' => 'ClaveErronea123#',
                ])->assertStatus(404);
        }

        $this->withServerVariables(['REMOTE_ADDR' => '190.20.30.40'])
            ->postJson('/api/auth/login', [
                'correo' => 'ip.login.extra@ugb.edu.sv',
                'contrasena' => 'ClaveErronea123#',
            ])->assertStatus(429);
    }
}
