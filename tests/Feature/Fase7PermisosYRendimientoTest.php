<?php

namespace Tests\Feature;

use App\Models\AreaPasantia;
use App\Models\AsignacionSupervision;
use App\Models\Empresa;
use App\Models\Estudiante;
use App\Models\FotoPerfil;
use App\Models\Pasante;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use App\Services\JwtService;
use Database\Seeders\Rendimiento5000PasantesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Fase7PermisosYRendimientoTest extends TestCase
{
    use RefreshDatabase;

    private function crearPersonal(
        string $correo,
        string $rol,
        string $nombres,
        string $apellidos,
        string $estadoUser = 'activo',
        string $estadoPersonal = 'activo'
    ): array {
        $user = User::create([
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => $rol,
            'estado' => $estadoUser,
        ]);

        PersonalAdministrativo::create([
            'user_id' => $user->id,
            'titulo' => 'Ing.',
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_institucional' => $correo,
            'cargo' => $rol === 'vice_decano' ? 'Vicedecano' : 'Supervisor',
            'rol' => $rol,
            'estado' => $estadoPersonal,
            'telefono' => '0000-0001',
            'direccion' => 'Campus Prueba',
            'facultad' => 'Facultad de Ciencia y Tecnología',
        ]);

        return [
            'user' => $user,
            'headers' => ['Authorization' => 'Bearer '.JwtService::generarToken($user)],
        ];
    }

    private function crearImagenPngMinima(): string
    {
        $img = imagecreatetruecolor(8, 8);
        $color = imagecolorallocate($img, 0, 11, 88);
        imagefill($img, 0, 0, $color);
        ob_start();
        imagepng($img);
        $bytes = (string) ob_get_clean();
        imagedestroy($img);

        return $bytes;
    }

    public function test_matriz_completa_de_permisos_lista_expediente_foto_catalogos_empresas_y_asignacion(): void
    {
        $vice = $this->crearPersonal('vice.f7@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $supDueno = $this->crearPersonal('supdueno.f7@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $supAjeno = $this->crearPersonal('supajeno.f7@ugb.edu.sv', 'supervisor', 'Mario', 'López');
        $supReasignado = $this->crearPersonal('supold.f7@ugb.edu.sv', 'supervisor', 'Marta', 'Flores');
        $inactivoUser = $this->crearPersonal('inactu.f7@ugb.edu.sv', 'supervisor', 'Pedro', 'Díaz', 'inactivo', 'activo');
        $inactivoPersonal = $this->crearPersonal('inactp.f7@ugb.edu.sv', 'supervisor', 'Rosa', 'Cruz', 'activo', 'inactivo');

        $est = Estudiante::create([
            'codigo_estudiante' => 'SMF701',
            'nombres' => 'Lucía',
            'apellidos' => 'Campos',
            'correo_secundario' => 'smf701@ugb.edu.sv',
            'es_estudiante_activo' => true,
            'condicion' => 'estudiante',
            'carrera' => 'Ingeniería en Sistemas y Redes Informáticas',
        ]);

        $userEst = User::create([
            'nombres' => 'Lucía',
            'apellidos' => 'Campos',
            'correo_institucional' => 'smf701@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);
        $headersEst = ['Authorization' => 'Bearer '.JwtService::generarToken($userEst)];

        $pngBytes = $this->crearImagenPngMinima();
        FotoPerfil::guardarParaUsuario(
            $userEst->id,
            'image/png',
            $pngBytes,
            8,
            8,
            hash('sha256', $pngBytes)
        );

        $areaBackend = AreaPasantia::where('codigo', 'backend')->firstOrFail();
        $empresa = Empresa::firstOrCreate(['nombre_normalizado' => 'cass'], ['nombre' => 'CASS']);

        $pasante = Pasante::create([
            'user_id' => $userEst->id,
            'estudiante_id' => $est->id,
            'supervisor_id' => $supDueno['user']->id,
            'empresa_id' => $empresa->id,
            'area_id' => $areaBackend->id,
            'fecha_inicio_pasantia' => '2026-06-01',
            'area' => 'Ingeniería en Sistemas',
            'tipo_pasantia' => 'interna',
            'estado' => 'en_proceso',
        ]);

        // Historial previo reasignado + asignación activa actual en supDueno
        AsignacionSupervision::create([
            'pasante_id' => $pasante->id,
            'supervisor_id' => $supReasignado['user']->id,
            'asignado_por_id' => $vice['user']->id,
            'estado' => 'reasignada',
            'fecha_asignacion' => now()->subDays(5),
        ]);
        AsignacionSupervision::create([
            'pasante_id' => $pasante->id,
            'supervisor_id' => $supDueno['user']->id,
            'asignado_por_id' => $vice['user']->id,
            'estado' => 'activa',
            'fecha_asignacion' => now(),
        ]);

        // 1. LISTA (/api/supervision/estudiantes) y filtro ?supervisor_id
        $this->withHeaders($supDueno['headers'])->getJson('/api/supervision/estudiantes')
            ->assertStatus(200)->assertJsonCount(1, 'data');
        $this->withHeaders($supDueno['headers'])->getJson('/api/supervision/estudiantes?supervisor_id='.$supAjeno['user']->id)
            ->assertStatus(403);
        $this->withHeaders($supAjeno['headers'])->getJson('/api/supervision/estudiantes')
            ->assertStatus(200)->assertJsonCount(0, 'data');
        $this->withHeaders($supReasignado['headers'])->getJson('/api/supervision/estudiantes')
            ->assertStatus(200)->assertJsonCount(0, 'data');
        $this->withHeaders($vice['headers'])->getJson('/api/supervision/estudiantes')
            ->assertStatus(200)->assertJsonCount(1, 'data');
        $this->withHeaders($vice['headers'])->getJson('/api/supervision/estudiantes?supervisor_id='.$supDueno['user']->id)
            ->assertStatus(200)->assertJsonCount(1, 'data');
        $this->withHeaders($headersEst)->getJson('/api/supervision/estudiantes')->assertStatus(403);
        $this->withHeaders($inactivoUser['headers'])->getJson('/api/supervision/estudiantes')->assertStatus(403);
        $this->withHeaders($inactivoPersonal['headers'])->getJson('/api/supervision/estudiantes')->assertStatus(403);

        // 2. EXPEDIENTE (/api/supervision/estudiantes/{id})
        $this->withHeaders($supDueno['headers'])->getJson("/api/supervision/estudiantes/{$pasante->id}")->assertStatus(200);
        $this->withHeaders($vice['headers'])->getJson("/api/supervision/estudiantes/{$pasante->id}")->assertStatus(200);
        $this->withHeaders($supAjeno['headers'])->getJson("/api/supervision/estudiantes/{$pasante->id}")->assertStatus(404);
        $this->withHeaders($supReasignado['headers'])->getJson("/api/supervision/estudiantes/{$pasante->id}")->assertStatus(404);
        $this->withHeaders($headersEst)->getJson("/api/supervision/estudiantes/{$pasante->id}")->assertStatus(403);
        $this->withHeaders($inactivoUser['headers'])->getJson("/api/supervision/estudiantes/{$pasante->id}")->assertStatus(403);
        $this->withHeaders($inactivoPersonal['headers'])->getJson("/api/supervision/estudiantes/{$pasante->id}")->assertStatus(403);

        // 3. FOTO (/api/supervision/estudiantes/{id}/foto)
        $this->withHeaders($supDueno['headers'])->get("/api/supervision/estudiantes/{$pasante->id}/foto")->assertStatus(200);
        $this->withHeaders($vice['headers'])->get("/api/supervision/estudiantes/{$pasante->id}/foto")->assertStatus(200);
        $this->withHeaders($supAjeno['headers'])->get("/api/supervision/estudiantes/{$pasante->id}/foto")->assertStatus(404);
        $this->withHeaders($supReasignado['headers'])->get("/api/supervision/estudiantes/{$pasante->id}/foto")->assertStatus(404);
        $this->withHeaders($headersEst)->get("/api/supervision/estudiantes/{$pasante->id}/foto")->assertStatus(403);
        $this->withHeaders($inactivoUser['headers'])->get("/api/supervision/estudiantes/{$pasante->id}/foto")->assertStatus(403);
        $this->withHeaders($inactivoPersonal['headers'])->get("/api/supervision/estudiantes/{$pasante->id}/foto")->assertStatus(403);

        // 4. CATÁLOGOS (/api/supervision/catalogos): cualquier supervisor/vicedecano activo sí; estudiante/inactivos no
        $this->withHeaders($supDueno['headers'])->getJson('/api/supervision/catalogos')->assertStatus(200);
        $this->withHeaders($supAjeno['headers'])->getJson('/api/supervision/catalogos')->assertStatus(200);
        $this->withHeaders($supReasignado['headers'])->getJson('/api/supervision/catalogos')->assertStatus(200);
        $this->withHeaders($vice['headers'])->getJson('/api/supervision/catalogos')->assertStatus(200);
        $this->withHeaders($headersEst)->getJson('/api/supervision/catalogos')->assertStatus(403);
        $this->withHeaders($inactivoUser['headers'])->getJson('/api/supervision/catalogos')->assertStatus(403);
        $this->withHeaders($inactivoPersonal['headers'])->getJson('/api/supervision/catalogos')->assertStatus(403);

        // 5. EMPRESAS (/api/supervision/empresas): exclusivo vicedecano
        $this->withHeaders($vice['headers'])->getJson('/api/supervision/empresas?search=ca')->assertStatus(200);
        $this->withHeaders($supDueno['headers'])->getJson('/api/supervision/empresas')->assertStatus(403);
        $this->withHeaders($supAjeno['headers'])->getJson('/api/supervision/empresas')->assertStatus(403);
        $this->withHeaders($supReasignado['headers'])->getJson('/api/supervision/empresas')->assertStatus(403);
        $this->withHeaders($headersEst)->getJson('/api/supervision/empresas')->assertStatus(403);
        $this->withHeaders($inactivoUser['headers'])->getJson('/api/supervision/empresas')->assertStatus(403);
        $this->withHeaders($inactivoPersonal['headers'])->getJson('/api/supervision/empresas')->assertStatus(403);

        // 6. ASIGNACIÓN (supervisores, pasantes-asignacion, POST asignar, PATCH actualizar, DELETE desasignar): exclusivo vicedecano
        $payloadAsignar = [
            'user_id' => $userEst->id,
            'supervisor_id' => $supAjeno['user']->id,
            'area_id' => $areaBackend->id,
            'empresa' => 'CASS',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-15',
        ];
        $payloadPatch = ['empresa' => 'CASS Actualizada'];

        foreach ([$supDueno['headers'], $supAjeno['headers'], $supReasignado['headers'], $headersEst, $inactivoUser['headers'], $inactivoPersonal['headers']] as $hdrNoVice) {
            $this->withHeaders($hdrNoVice)->getJson('/api/supervision/supervisores')->assertStatus(403);
            $this->withHeaders($hdrNoVice)->getJson('/api/supervision/pasantes-asignacion')->assertStatus(403);
            $this->withHeaders($hdrNoVice)->postJson('/api/supervision/asignar', $payloadAsignar)->assertStatus(403);
            $this->withHeaders($hdrNoVice)->patchJson("/api/supervision/asignaciones/{$pasante->id}", $payloadPatch)->assertStatus(403);
            $this->withHeaders($hdrNoVice)->deleteJson("/api/supervision/asignaciones/{$pasante->id}")->assertStatus(403);
        }

        // Vicedecano sí puede ejecutar todo el flujo de asignación
        $this->withHeaders($vice['headers'])->getJson('/api/supervision/supervisores')->assertStatus(200);
        $this->withHeaders($vice['headers'])->getJson('/api/supervision/pasantes-asignacion')->assertStatus(200);
        $this->withHeaders($vice['headers'])->patchJson("/api/supervision/asignaciones/{$pasante->id}", $payloadPatch)->assertStatus(200);
        $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', $payloadAsignar)->assertStatus(200);
        $this->withHeaders($vice['headers'])->deleteJson("/api/supervision/asignaciones/{$pasante->id}")->assertStatus(200);
    }

    public function test_seeder_rendimiento_5000_esta_bloqueado_en_produccion(): void
    {
        $this->app->detectEnvironment(static fn (): string => 'production');

        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('bloqueado');
            (new Rendimiento5000PasantesSeeder)->run();
        } finally {
            $this->app->detectEnvironment(static fn (): string => 'testing');
        }
    }

    public function test_comando_pasantes_vincular_estudiantes_es_repetible_y_vincula_por_correo_o_codigo(): void
    {
        $estCorreo = Estudiante::create([
            'codigo_estudiante' => 'SMV701',
            'nombres' => 'Ana',
            'apellidos' => 'Ruiz',
            'correo_secundario' => 'ana.ruiz@ugb.edu.sv',
            'es_estudiante_activo' => true,
            'condicion' => 'estudiante',
            'carrera' => 'Sistemas',
        ]);

        $estCodigo = Estudiante::create([
            'codigo_estudiante' => 'SMV702',
            'nombres' => 'Luis',
            'apellidos' => 'Paz',
            'correo_secundario' => 'otro.smv702@example.com',
            'es_estudiante_activo' => true,
            'condicion' => 'estudiante',
            'carrera' => 'Sistemas',
        ]);

        $userCorreo = User::create([
            'nombres' => 'Ana',
            'apellidos' => 'Ruiz',
            'correo_institucional' => 'ANA.RUIZ@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        $userCodigo = User::create([
            'nombres' => 'Luis',
            'apellidos' => 'Paz',
            'correo_institucional' => 'smv702@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        $p1 = Pasante::create([
            'user_id' => $userCorreo->id,
            'estudiante_id' => null,
            'area' => 'Sistemas',
            'tipo_pasantia' => 'interna',
            'estado' => 'en_proceso',
        ]);

        $p2 = Pasante::create([
            'user_id' => $userCodigo->id,
            'estudiante_id' => null,
            'area' => 'Sistemas',
            'tipo_pasantia' => 'interna',
            'estado' => 'en_proceso',
        ]);

        $this->artisan('pasantes:vincular-estudiantes')->assertSuccessful();

        $this->assertSame($estCorreo->id, $p1->fresh()->estudiante_id);
        $this->assertSame($estCodigo->id, $p2->fresh()->estudiante_id);

        // Segunda corrida idempotente
        $this->artisan('pasantes:vincular-estudiantes')
            ->expectsOutputToContain('Vinculados ahora: 0')
            ->assertSuccessful();
    }
}
