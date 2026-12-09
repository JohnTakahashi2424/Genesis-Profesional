<?php

namespace Tests\Feature;

use App\Models\CodigoRecuperacion;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use App\Services\JwtService;
use Database\Seeders\PersonalAdministrativoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PersonalAdministrativoAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_supervisor_activo_se_registra_en_users_genera_jwt_y_redirige_a_supervisor(): void
    {
        PersonalAdministrativo::create([
            'nombres' => 'Ana',
            'apellidos' => 'Supervisora',
            'correo_institucional' => 'ana.supervisora@ugb.edu.sv',
            'cargo' => 'supervisor',
            'rol' => 'supervisor',
            'estado' => 'activo',
            'telefono' => '0000-2010',
            'direccion' => 'Dirección de prueba #10',
        ]);

        $registro = $this->postJson('/api/auth/registro', [
            'nombres' => 'Ana',
            'apellidos' => 'Supervisora',
            'correo' => 'ana.supervisora@ugb.edu.sv',
            'contrasena' => 'ClavePrueba123#',
        ]);

        $registro->assertStatus(201)
            ->assertJsonPath('usuario.rol', 'supervisor');

        $this->assertDatabaseHas('users', [
            'correo_institucional' => 'ana.supervisora@ugb.edu.sv',
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);

        $user = User::where('correo_institucional', 'ana.supervisora@ugb.edu.sv')->firstOrFail();
        $this->assertDatabaseHas('personal_administrativo', [
            'correo_institucional' => 'ana.supervisora@ugb.edu.sv',
            'user_id' => $user->id,
        ]);

        $login = $this->postJson('/api/auth/login', [
            'correo' => 'ana.supervisora@ugb.edu.sv',
            'contrasena' => 'ClavePrueba123#',
        ]);

        $login->assertStatus(200)
            ->assertJsonPath('usuario.rol', 'supervisor')
            ->assertJsonPath('redireccion', '/supervisor');

        $token = $login->json('token');
        $this->assertNotEmpty($token);

        $payload = JwtService::validarToken($token);
        $this->assertNotNull($payload);
        $this->assertSame('supervisor', $payload->user->rol);
    }

    public function test_vicedecano_activo_inicia_sesion_con_jwt_y_redirige_a_vicedecano(): void
    {
        PersonalAdministrativo::create([
            'nombres' => 'Carlos',
            'apellidos' => 'Vicedecano',
            'correo_institucional' => 'carlos.vicedecano@ugb.edu.sv',
            'cargo' => 'vice_decano',
            'rol' => 'vice_decano',
            'estado' => 'activo',
            'telefono' => '0000-2011',
            'direccion' => 'Decanato Prueba',
        ]);

        $this->postJson('/api/auth/registro', [
            'nombres' => 'Carlos',
            'apellidos' => 'Vicedecano',
            'correo' => 'carlos.vicedecano@ugb.edu.sv',
            'contrasena' => 'ClavePrueba123#',
        ])->assertStatus(201)
          ->assertJsonPath('usuario.rol', 'vice_decano');

        $login = $this->postJson('/api/auth/login', [
            'correo' => 'carlos.vicedecano@ugb.edu.sv',
            'contrasena' => 'ClavePrueba123#',
        ]);

        $login->assertStatus(200)
            ->assertJsonPath('usuario.rol', 'vice_decano')
            ->assertJsonPath('usuario.cargo', 'vice_decano')
            ->assertJsonPath('redireccion', '/vicedecano');

        $payload = JwtService::validarToken($login->json('token'));
        $this->assertNotNull($payload);
        $this->assertSame('vice_decano', $payload->user->rol);
    }

    public function test_personal_administrativo_inactivo_es_rechazado_en_verificar_registro_y_login(): void
    {
        PersonalAdministrativo::create([
            'nombres' => 'Supervisor',
            'apellidos' => 'Inactivo',
            'correo_institucional' => 'inactivo.admin@ugb.edu.sv',
            'cargo' => 'supervisor',
            'rol' => 'supervisor',
            'estado' => 'inactivo',
        ]);

        $this->postJson('/api/auth/verificar-correo', [
            'correo' => 'inactivo.admin@ugb.edu.sv',
        ])->assertStatus(422)
          ->assertJsonPath('disponible', false);

        $this->postJson('/api/auth/registro', [
            'nombres' => 'Supervisor',
            'apellidos' => 'Inactivo',
            'correo' => 'inactivo.admin@ugb.edu.sv',
            'contrasena' => 'ClavePrueba123#',
        ])->assertStatus(403);

        // Incluso si existiera cuenta activa en users, personal_administrativo inactivo bloquea login
        User::create([
            'nombres' => 'Supervisor',
            'apellidos' => 'Inactivo',
            'correo_institucional' => 'inactivo.admin@ugb.edu.sv',
            'password' => 'ClavePrueba123#',
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);

        $this->postJson('/api/auth/login', [
            'correo' => 'inactivo.admin@ugb.edu.sv',
            'contrasena' => 'ClavePrueba123#',
        ])->assertStatus(403);
    }

    public function test_registro_administrativo_exige_dominio_institucional_ugb(): void
    {
        $this->postJson('/api/auth/registro', [
            'nombres' => 'Externo',
            'apellidos' => 'Admin',
            'correo' => 'externo@gmail.com',
            'contrasena' => 'ClavePrueba123#',
        ])->assertStatus(422);
    }

    public function test_personal_administrativo_seeder_crea_datos_y_falla_en_produccion(): void
    {
        $this->seed(PersonalAdministrativoSeeder::class);

        $this->assertDatabaseHas('personal_administrativo', [
            'correo_institucional' => 'supervisor.demo@ugb.edu.sv',
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);
        $this->assertDatabaseHas('personal_administrativo', [
            'correo_institucional' => 'vicedecano.demo@ugb.edu.sv',
            'rol' => 'vice_decano',
            'estado' => 'activo',
        ]);
        $this->assertDatabaseHas('personal_administrativo', [
            'correo_institucional' => 'supervisor.inactivo@ugb.edu.sv',
            'rol' => 'supervisor',
            'estado' => 'inactivo',
        ]);

        $this->app->detectEnvironment(static fn (): string => 'production');
        $this->expectException(\RuntimeException::class);
        (new PersonalAdministrativoSeeder())->run();
    }
}
