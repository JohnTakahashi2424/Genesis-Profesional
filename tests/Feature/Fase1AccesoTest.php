<?php

namespace Tests\Feature;

use App\Models\CodigoRecuperacion;
use App\Models\Estudiante;
use App\Models\Pasante;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class Fase1AccesoTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_estudiante_conserva_contrato_de_main(): void
    {
        Cache::flush();

        $correo = 'smis100001@ugb.edu.sv';
        Estudiante::create([
            'codigo_estudiante' => 'SMIS100001',
            'nombres' => 'Lucia',
            'apellidos' => 'Castro',
            'correo_principal' => $correo,
            'correo_secundario' => $correo,
            'es_estudiante_activo' => true,
            'carrera' => 'Ingeniería en Sistemas y Redes Informáticas',
        ]);
        User::create([
            'nombres' => 'Lucia',
            'apellidos' => 'Castro',
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveMain123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        // Cuenta inexistente -> 404 (conservado de main)
        $this->postJson('/api/auth/login', [
            'correo' => 'inexistente.main@ugb.edu.sv',
            'contrasena' => 'ClaveMain123#',
        ])->assertStatus(404);

        // Contraseña incorrecta -> 401 (conservado de main)
        $this->postJson('/api/auth/login', [
            'correo' => $correo,
            'contrasena' => 'Incorrecta999',
        ])->assertStatus(401);

        // Login exitoso -> 200 con token, datos académicos y redirección /pasante
        $this->postJson('/api/auth/login', [
            'correo' => $correo,
            'contrasena' => 'ClaveMain123#',
        ])->assertStatus(200)
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('redireccion', '/pasante')
            ->assertJsonPath('usuario.rol', 'estudiante')
            ->assertJsonPath('usuario.codigo_estudiante', 'SMIS100001')
            ->assertJsonStructure(['token', 'usuario']);
    }

    public function test_dominio_rechaza_otros_dominios_subdominios_y_variantes_en_todos_los_endpoints(): void
    {
        Cache::flush();

        // La ruta antigua de código previo al registro ya no debe existir
        $this->postJson('/api/auth/registro/enviar-codigo', ['correo' => 'alu@ugb.edu.sv'])
            ->assertStatus(404);

        $correosInvalidos = [
            'persona@gmail.com',
            'persona@sub.ugb.edu.sv',
            'persona@ugb.edu.sv.com',
        ];

        foreach ($correosInvalidos as $bad) {
            $this->postJson('/api/auth/verificar-correo', ['correo' => $bad])->assertStatus(422);
            $this->postJson('/api/auth/registro', [
                'nombres' => 'Juan',
                'apellidos' => 'Perez',
                'correo' => $bad,
                'contrasena' => 'ClavePrueba123#',
            ])->assertStatus(422);
            $this->postJson('/api/auth/login', [
                'correo' => $bad,
                'contrasena' => 'ClavePrueba123#',
            ])->assertStatus(422);
            $this->postJson('/api/auth/verificar-correo-recuperacion', ['correo' => $bad])->assertStatus(422);
            $this->postJson('/api/auth/enviar-codigo', ['correo' => $bad])->assertStatus(422);
            $this->postJson('/api/auth/verificar-codigo', ['correo' => $bad, 'codigo' => '123456'])->assertStatus(422);
            $this->postJson('/api/auth/recuperar', [
                'correo' => $bad,
                'codigo' => '123456',
                'contrasena' => 'ClavePrueba123#',
                'contrasena_confirmation' => 'ClavePrueba123#',
            ])->assertStatus(422);
        }
    }

    public function test_registro_sin_codigo_valida_padron_activo_y_rechaza_inactivo_o_fuera(): void
    {
        Estudiante::create([
            'codigo_estudiante' => 'SMF101',
            'nombres' => 'Marta',
            'apellidos' => 'Rivas',
            'correo_principal' => 'smf101@ugb.edu.sv',
            'correo_secundario' => 'smf101@ugb.edu.sv',
            'es_estudiante_activo' => true,
            'carrera' => 'Sistemas',
        ]);

        Estudiante::create([
            'codigo_estudiante' => 'SMF102',
            'nombres' => 'Pedro',
            'apellidos' => 'Inactivo',
            'correo_principal' => 'smf102@ugb.edu.sv',
            'correo_secundario' => 'smf102@ugb.edu.sv',
            'es_estudiante_activo' => false,
            'carrera' => 'Sistemas',
        ]);

        // Fuera del padrón -> 400
        $this->postJson('/api/auth/registro', [
            'nombres' => 'Nadie',
            'apellidos' => 'Externo',
            'correo' => 'nadie.externo@ugb.edu.sv',
            'contrasena' => 'ClavePrueba123#',
        ])->assertStatus(400);

        // Inactivo en el padrón -> 403
        $this->postJson('/api/auth/registro', [
            'nombres' => 'Pedro',
            'apellidos' => 'Inactivo',
            'correo' => 'smf102@ugb.edu.sv',
            'contrasena' => 'ClavePrueba123#',
        ])->assertStatus(403);

        // Activo en padrón se registra SIN código -> 201
        $this->postJson('/api/auth/registro', [
            'nombres' => 'Marta',
            'apellidos' => 'Rivas',
            'correo' => 'smf101@ugb.edu.sv',
            'contrasena' => 'ClavePrueba123#',
        ])->assertStatus(201)->assertJsonPath('usuario.rol', 'estudiante');
    }

    public function test_login_pasante_permite_activo_y_egresado_en_proceso_pero_rechaza_inactivo_sin_pasantia(): void
    {
        Cache::flush();

        // Caso A: es_estudiante_activo = true (sin pasantía aún) -> 200
        $estActivo = Estudiante::create([
            'codigo_estudiante' => 'SME1001',
            'nombres' => 'Activo',
            'apellidos' => 'Padron',
            'correo_principal' => 'sme1001@ugb.edu.sv',
            'correo_secundario' => 'sme1001@ugb.edu.sv',
            'es_estudiante_activo' => true,
        ]);
        User::create([
            'nombres' => 'Activo',
            'apellidos' => 'Padron',
            'correo_institucional' => 'sme1001@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        $this->postJson('/api/auth/login', [
            'correo' => 'sme1001@ugb.edu.sv',
            'contrasena' => 'ClaveDemo123#',
        ])->assertStatus(200);

        // Caso B: egresado con es_estudiante_activo = false PERO pasantía en_proceso -> 200 en login y middleware
        $estEgresado = Estudiante::create([
            'codigo_estudiante' => 'SME1002',
            'nombres' => 'Egresado',
            'apellidos' => 'Pasantia',
            'correo_principal' => 'sme1002@ugb.edu.sv',
            'correo_secundario' => 'sme1002@ugb.edu.sv',
            'es_estudiante_activo' => false,
        ]);
        $userEgresado = User::create([
            'nombres' => 'Egresado',
            'apellidos' => 'Pasantia',
            'correo_institucional' => 'sme1002@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);
        Pasante::create([
            'user_id' => $userEgresado->id,
            'estudiante_id' => $estEgresado->id,
            'area' => 'Sistemas',
            'estado' => 'en_proceso',
        ]);

        $loginEgresado = $this->postJson('/api/auth/login', [
            'correo' => 'sme1002@ugb.edu.sv',
            'contrasena' => 'ClaveDemo123#',
        ]);
        $loginEgresado->assertStatus(200);

        $this->withHeader('Authorization', 'Bearer ' . $loginEgresado->json('token'))
            ->getJson('/api/pasante/estado')
            ->assertStatus(200);

        // Caso C: estudiante inactivo en padrón sin pasantía en_proceso -> 403 CUENTA_INACTIVA en login y middleware
        Estudiante::create([
            'codigo_estudiante' => 'SME1003',
            'nombres' => 'Baja',
            'apellidos' => 'SinPasantia',
            'correo_principal' => 'sme1003@ugb.edu.sv',
            'correo_secundario' => 'sme1003@ugb.edu.sv',
            'es_estudiante_activo' => false,
        ]);
        $userInactivoPadron = User::create([
            'nombres' => 'Baja',
            'apellidos' => 'SinPasantia',
            'correo_institucional' => 'sme1003@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        $this->postJson('/api/auth/login', [
            'correo' => 'sme1003@ugb.edu.sv',
            'contrasena' => 'ClaveDemo123#',
        ])->assertStatus(403)->assertJsonPath('codigo', 'CUENTA_INACTIVA');

        $this->withHeader('Authorization', 'Bearer ' . JwtService::generarToken($userInactivoPadron))
            ->getJson('/api/pasante/estado')
            ->assertStatus(403)
            ->assertJsonPath('codigo', 'CUENTA_INACTIVA');
    }

    public function test_supervisor_sin_registro_user_inactivo_y_rol_admin_rechazados(): void
    {
        Cache::flush();

        // 1. Supervisor sin registro en personal_administrativo (caso equivalente al usuario #2)
        $supSinRegistro = User::create([
            'nombres' => 'Huerfano',
            'apellidos' => 'Sup',
            'correo_institucional' => 'sup.huerfano@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);

        $this->postJson('/api/auth/login', [
            'correo' => 'sup.huerfano@ugb.edu.sv',
            'contrasena' => 'ClaveDemo123#',
        ])->assertStatus(403)->assertJsonPath('codigo', 'CUENTA_INACTIVA');

        $this->withHeader('Authorization', 'Bearer ' . JwtService::generarToken($supSinRegistro))
            ->getJson('/api/supervision/resumen')
            ->assertStatus(403)
            ->assertJsonPath('codigo', 'CUENTA_INACTIVA');

        // 2. Usuario inactivo en users
        $userInactivo = User::create([
            'nombres' => 'Cuenta',
            'apellidos' => 'Inactiva',
            'correo_institucional' => 'cuenta.inactiva@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'supervisor',
            'estado' => 'inactivo',
        ]);
        PersonalAdministrativo::create([
            'user_id' => $userInactivo->id,
            'nombres' => 'Cuenta',
            'apellidos' => 'Inactiva',
            'correo_institucional' => 'cuenta.inactiva@ugb.edu.sv',
            'cargo' => 'supervisor',
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);

        $this->postJson('/api/auth/login', [
            'correo' => 'cuenta.inactiva@ugb.edu.sv',
            'contrasena' => 'ClaveDemo123#',
        ])->assertStatus(403)->assertJsonPath('codigo', 'CUENTA_INACTIVA');

        // 3. Rol 'admin' (y cualquier rol desconocido) rechazado en login y middleware
        $adminUser = User::create([
            'nombres' => 'Rol',
            'apellidos' => 'Admin',
            'correo_institucional' => 'rol.admin@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'admin',
            'estado' => 'activo',
        ]);

        $this->postJson('/api/auth/login', [
            'correo' => 'rol.admin@ugb.edu.sv',
            'contrasena' => 'ClaveDemo123#',
        ])->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer ' . JwtService::generarToken($adminUser))
            ->getJson('/api/supervision/resumen')
            ->assertStatus(403);
    }

    public function test_rol_distinto_entre_users_y_personal_actualiza_al_del_padron_con_log_y_soporta_mayusculas(): void
    {
        Mail::fake();
        Cache::flush();
        Log::spy();

        $supUser = User::create([
            'nombres' => 'Cambio',
            'apellidos' => 'Rol',
            'correo_institucional' => 'cambio.rol@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);
        PersonalAdministrativo::create([
            'user_id' => $supUser->id,
            'nombres' => 'Cambio',
            'apellidos' => 'Rol',
            'correo_institucional' => 'cambio.rol@ugb.edu.sv',
            'cargo' => 'Vicedecano',
            'rol' => 'vice_decano',
            'estado' => 'activo',
        ]);

        // Login con mayúsculas y espacios alrededor
        $login = $this->postJson('/api/auth/login', [
            'correo' => '  CaMbIo.RoL@UGB.EDU.SV  ',
            'contrasena' => 'ClaveDemo123#',
        ]);

        $login->assertStatus(200)
            ->assertJsonPath('usuario.rol', 'vice_decano')
            ->assertJsonPath('redireccion', '/vicedecano');

        $supUser->refresh();
        $this->assertSame('vice_decano', $supUser->rol);

        Log::shouldHaveReceived('info')->atLeast()->once();

        // Recuperación también busca sin distinguir mayúsculas y espacios
        $this->postJson('/api/auth/verificar-correo-recuperacion', [
            'correo' => '  CAMBIO.ROL@UGB.EDU.SV ',
        ])->assertStatus(200)->assertJsonPath('existe', true);

        $this->postJson('/api/auth/enviar-codigo', [
            'correo' => '  CAMBIO.ROL@UGB.EDU.SV ',
        ])->assertStatus(200)->assertJsonPath('tiempo_expiracion_segundos', 90);
    }

    public function test_recuperacion_codigo_vigente_89s_y_expirado_91s_y_comando_vinculo(): void
    {
        // Validar ventana exacta 89s vs 91s de CodigoRecuperacion::SEGUNDOS_VIGENCIA
        $user = User::create([
            'nombres' => 'Timer',
            'apellidos' => 'User',
            'correo_institucional' => 'timer90@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);
        Estudiante::create([
            'codigo_estudiante' => 'timer90',
            'nombres' => 'Timer',
            'apellidos' => 'User',
            'correo_principal' => 'timer90@ugb.edu.sv',
            'correo_secundario' => 'timer90@ugb.edu.sv',
            'es_estudiante_activo' => true,
        ]);

        $gen = CodigoRecuperacion::generarParaCorreo('timer90@ugb.edu.sv', 'recuperacion');

        $this->travel(89)->seconds();
        $this->postJson('/api/auth/verificar-codigo', [
            'correo' => 'timer90@ugb.edu.sv',
            'codigo' => $gen['codigo_plano'],
        ])->assertStatus(200)->assertJsonPath('valido', true);

        $this->travel(2)->seconds(); // total 91 segundos
        $this->postJson('/api/auth/verificar-codigo', [
            'correo' => 'timer90@ugb.edu.sv',
            'codigo' => $gen['codigo_plano'],
        ])->assertStatus(422)->assertJsonPath('valido', false);
        $this->travelBack();

        // Comando personal:vincular-usuarios (repetible e insensible a mayúsculas)
        $uVin = User::create([
            'nombres' => 'Vinc',
            'apellidos' => 'Test',
            'correo_institucional' => 'Vinc.Mayus@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);
        $pVin = PersonalAdministrativo::create([
            'nombres' => 'Vinc',
            'apellidos' => 'Test',
            'correo_institucional' => 'vinc.mayus@ugb.edu.sv',
            'cargo' => 'supervisor',
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);
        $pSinCuenta = PersonalAdministrativo::create([
            'nombres' => 'Sin',
            'apellidos' => 'Cuenta',
            'correo_institucional' => 'sin.cuenta@ugb.edu.sv',
            'cargo' => 'supervisor',
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);

        $this->artisan('personal:vincular-usuarios')->assertExitCode(0);
        $this->artisan('personal:vincular-usuarios')->assertExitCode(0);

        $this->assertSame($uVin->id, (int) $pVin->fresh()->user_id);
        $this->assertNull($pSinCuenta->fresh()->user_id);
    }
}
