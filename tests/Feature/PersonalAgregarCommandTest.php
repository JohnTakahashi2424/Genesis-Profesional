<?php

namespace Tests\Feature;

use App\Models\Estudiante;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class PersonalAgregarCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_alta_repetible_y_actualizacion_en_personal_administrativo(): void
    {
        Log::spy();

        $this->artisan('personal:agregar', [
            '--nombres' => 'Ana María',
            '--apellidos' => 'López Pérez',
            '--correo' => 'ana.lopez@ugb.edu.sv',
            '--rol' => 'vice_decano',
            '--facultad' => 'Ciencia y Tecnología',
            '--titulo' => 'MSc.',
            '--force' => true,
        ])
            ->expectsOutputToContain('creado correctamente')
            ->assertExitCode(0);

        $this->assertDatabaseHas('personal_administrativo', [
            'nombres' => 'Ana María',
            'apellidos' => 'López Pérez',
            'correo_institucional' => 'ana.lopez@ugb.edu.sv',
            'rol' => 'vice_decano',
            'cargo' => 'vice_decano',
            'estado' => 'activo',
            'facultad' => 'Ciencia y Tecnología',
            'titulo' => 'MSc.',
        ]);

        // Segunda ejecución sobre el mismo correo: actualiza sin duplicar
        $this->artisan('personal:agregar', [
            '--nombres' => 'Ana M.',
            '--apellidos' => 'López',
            '--correo' => 'ana.lopez@ugb.edu.sv',
            '--rol' => 'supervisor',
            '--facultad' => 'Ingeniería',
            '--titulo' => 'Ing.',
            '--force' => true,
        ])
            ->expectsOutputToContain('actualizado correctamente')
            ->assertExitCode(0);

        $this->assertSame(
            1,
            PersonalAdministrativo::where('correo_institucional', 'ana.lopez@ugb.edu.sv')->count()
        );
        $this->assertDatabaseHas('personal_administrativo', [
            'correo_institucional' => 'ana.lopez@ugb.edu.sv',
            'nombres' => 'Ana M.',
            'rol' => 'supervisor',
            'cargo' => 'supervisor',
            'facultad' => 'Ingeniería',
            'titulo' => 'Ing.',
        ]);

        Log::shouldHaveReceived('info')->twice();
    }

    public function test_rechaza_correo_si_pertenece_a_estudiantes(): void
    {
        Estudiante::create([
            'codigo_estudiante' => 'SMIS001122',
            'nombres' => 'Carlos',
            'apellidos' => 'Est',
            'correo_principal' => 'smis001122@ugb.edu.sv',
            'correo_secundario' => 'carlos.est@ugb.edu.sv',
            'es_estudiante_activo' => true,
        ]);

        $this->artisan('personal:agregar', [
            '--nombres' => 'Carlos',
            '--apellidos' => 'Est',
            '--correo' => 'carlos.est@ugb.edu.sv',
            '--rol' => 'supervisor',
            '--force' => true,
        ])
            ->expectsOutputToContain('pertenece a un estudiante')
            ->assertExitCode(1);

        $this->assertDatabaseMissing('personal_administrativo', [
            'correo_institucional' => 'carlos.est@ugb.edu.sv',
        ]);
    }

    public function test_rechaza_otro_dominio_mayusculas_y_espacios(): void
    {
        foreach ([
            'externo@gmail.com',
            'sub@mail.ugb.edu.sv',
            'Mayus@ugb.edu.sv',
            'con espacio@ugb.edu.sv',
        ] as $correoInvalido) {
            $this->artisan('personal:agregar', [
                '--nombres' => 'Prueba',
                '--apellidos' => 'Dominio',
                '--correo' => $correoInvalido,
                '--rol' => 'supervisor',
                '--force' => true,
            ])->assertExitCode(1);
        }

        $this->assertSame(0, PersonalAdministrativo::count());
    }

    public function test_rechaza_rol_invalido_y_longitudes_excedidas(): void
    {
        $this->artisan('personal:agregar', [
            '--nombres' => 'Admin',
            '--apellidos' => 'Invalido',
            '--correo' => 'admin.inv@ugb.edu.sv',
            '--rol' => 'admin',
            '--force' => true,
        ])
            ->expectsOutputToContain('--rol debe ser exactamente')
            ->assertExitCode(1);

        $this->artisan('personal:agregar', [
            '--nombres' => 'Ing',
            '--apellidos' => 'Corto',
            '--correo' => 'titulo.largo@ugb.edu.sv',
            '--rol' => 'supervisor',
            '--titulo' => str_repeat('X', 21),
            '--force' => true,
        ])->assertExitCode(1);

        $this->assertSame(0, PersonalAdministrativo::count());
    }

    public function test_pide_confirmacion_sin_force_y_vincula_usuario_existente(): void
    {
        $user = User::create([
            'nombres' => 'Laura',
            'apellidos' => 'Supervisor',
            'correo_institucional' => 'laura.sup@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);

        // Cancelación sin --force no inserta
        $this->artisan('personal:agregar', [
            '--nombres' => 'Laura',
            '--apellidos' => 'Supervisor',
            '--correo' => 'laura.sup@ugb.edu.sv',
            '--rol' => 'supervisor',
        ])
            ->expectsConfirmation('¿Confirmas crear el registro de personal administrativo (supervisor)?', 'no')
            ->assertExitCode(1);

        $this->assertDatabaseMissing('personal_administrativo', [
            'correo_institucional' => 'laura.sup@ugb.edu.sv',
        ]);

        // Confirmación positiva sí crea y vincula user_id
        $this->artisan('personal:agregar', [
            '--nombres' => 'Laura',
            '--apellidos' => 'Supervisor',
            '--correo' => 'laura.sup@ugb.edu.sv',
            '--rol' => 'supervisor',
        ])
            ->expectsConfirmation('¿Confirmas crear el registro de personal administrativo (supervisor)?', 'yes')
            ->assertExitCode(0);

        $this->assertDatabaseHas('personal_administrativo', [
            'correo_institucional' => 'laura.sup@ugb.edu.sv',
            'user_id' => $user->id,
            'estado' => 'activo',
        ]);
    }
}
