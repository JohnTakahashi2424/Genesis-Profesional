<?php

namespace Tests\Feature;

use App\Models\AreaPasantia;
use App\Models\AuditoriaUsuario;
use App\Models\Estudiante;
use App\Models\Pasante;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * "Encargado" es la persona de la EMPRESA que tiene al pasante a su cargo
 * (pasantes.encargado_nombre). Nunca debe confundirse con el supervisor.
 */
class EncargadoEmpresaTest extends TestCase
{
    use RefreshDatabase;

    private function crearPersonal(string $correo, string $rol, string $nombres, string $apellidos): array
    {
        $user = User::create([
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => $rol,
            'estado' => 'activo',
        ]);

        PersonalAdministrativo::create([
            'user_id' => $user->id,
            'titulo' => 'Ing.',
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_institucional' => $correo,
            'cargo' => $rol === 'vice_decano' ? 'Vicedecano' : 'Supervisor',
            'rol' => $rol,
            'estado' => 'activo',
            'telefono' => '0000-0001',
            'direccion' => 'Campus Prueba',
            'facultad' => 'Facultad de Ciencia y Tecnología',
        ]);

        return [
            'user' => $user,
            'headers' => ['Authorization' => 'Bearer '.JwtService::generarToken($user)],
        ];
    }

    private function crearUsuarioEstudiante(string $codigo, string $nombres, string $apellidos): User
    {
        $correo = strtolower($codigo).'@ugb.edu.sv';

        Estudiante::create([
            'codigo_estudiante' => $codigo,
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_secundario' => $correo,
            'es_estudiante_activo' => true,
            'condicion' => 'estudiante',
            'carrera' => 'Ingeniería en Sistemas y Redes Informáticas',
        ]);

        return User::create([
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);
    }

    /**
     * Crea vicedecano, supervisor y un pasante asignado con el encargado indicado.
     *
     * @return array{vice: array, sup: array, estudiante: User, pasante_id: int}
     */
    private function escenarioAsignado(string $encargado = 'Ing. Ana Ramírez'): array
    {
        $vice = $this->crearPersonal('vice.enc@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $sup = $this->crearPersonal('sup.enc@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $est = $this->crearUsuarioEstudiante('SMENC1', 'Dallana', 'Campos');

        $res = $this->withHeaders($vice['headers'])
            ->postJson('/api/supervision/asignar', $this->payloadAsignar($est->id, $sup['user']->id, $encargado))
            ->assertStatus(200);

        return [
            'vice' => $vice,
            'sup' => $sup,
            'estudiante' => $est,
            'pasante_id' => (int) $res->json('data.pasante_id'),
        ];
    }

    private function payloadAsignar(int $userId, int $supervisorId, ?string $encargado): array
    {
        $payload = [
            'user_id' => $userId,
            'supervisor_id' => $supervisorId,
            'area_id' => AreaPasantia::where('codigo', 'backend')->firstOrFail()->id,
            'empresa' => 'CASS',
            'fecha_inicio' => '2026-06-01',
        ];
        if ($encargado !== null) {
            $payload['encargado_nombre'] = $encargado;
        }

        return $payload;
    }

    public function test_asignar_exige_encargado_y_lo_guarda_normalizado(): void
    {
        $vice = $this->crearPersonal('vice.req@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $sup = $this->crearPersonal('sup.req@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $est = $this->crearUsuarioEstudiante('SMREQ1', 'Dallana', 'Campos');

        $this->withHeaders($vice['headers'])
            ->postJson('/api/supervision/asignar', $this->payloadAsignar($est->id, $sup['user']->id, null))
            ->assertStatus(422)
            ->assertJsonPath('errores.encargado_nombre.0', 'El encargado en la empresa es obligatorio.');

        $this->withHeaders($vice['headers'])
            ->postJson('/api/supervision/asignar', $this->payloadAsignar($est->id, $sup['user']->id, '   '))
            ->assertStatus(422);

        $this->assertDatabaseCount('pasantes', 0);

        $res = $this->withHeaders($vice['headers'])
            ->postJson('/api/supervision/asignar', $this->payloadAsignar($est->id, $sup['user']->id, "  Ing.   Ana \t Ramírez  "))
            ->assertStatus(200)
            ->assertJsonPath('data.encargado_nombre', 'Ing. Ana Ramírez');

        $pasanteId = (int) $res->json('data.pasante_id');
        $this->assertDatabaseHas('pasantes', ['id' => $pasanteId, 'encargado_nombre' => 'Ing. Ana Ramírez']);

        // La pantalla del vicedecano recibe el encargado para precargar formulario y modal
        $fila = collect($this->withHeaders($vice['headers'])
            ->getJson('/api/supervision/pasantes-asignacion')
            ->assertStatus(200)
            ->json('data'))->firstWhere('pasante_id', $pasanteId);
        $this->assertSame('Ing. Ana Ramírez', $fila['encargado_nombre']);

        // Primera asignación auditada (valor anterior null)
        $auditoria = AuditoriaUsuario::where('accion', 'actualizar_encargado_empresa')->sole();
        $this->assertSame($vice['user']->id, $auditoria->actor_user_id);
        $this->assertSame($est->id, $auditoria->objetivo_user_id);
        $this->assertNull($auditoria->valor_anterior['encargado_nombre']);
        $this->assertSame('Ing. Ana Ramírez', $auditoria->valor_nuevo['encargado_nombre']);
    }

    public function test_validacion_acepta_titulos_y_nombres_compuestos(): void
    {
        $ctx = $this->escenarioAsignado();

        foreach (['Ing. Ana Ramírez', 'Lic. José-Luis Pérez', 'María López', 'Ñoño Güell', 'Ana M.'] as $valido) {
            $this->withHeaders($ctx['vice']['headers'])
                ->patchJson("/api/supervision/asignaciones/{$ctx['pasante_id']}", ['encargado_nombre' => $valido])
                ->assertStatus(200)
                ->assertJsonPath('data.encargado_nombre', $valido);

            $this->assertDatabaseHas('pasantes', ['id' => $ctx['pasante_id'], 'encargado_nombre' => $valido]);
        }
    }

    public function test_validacion_rechaza_valores_invalidos_sin_modificar_el_dato(): void
    {
        $ctx = $this->escenarioAsignado('María López');

        $invalidos = ['...', '--', '123', '<b>Ana</b>', "O'Neill", 'Ana2', 'Ana..López', '-Ana', '', '   ', str_repeat('a', 151)];

        foreach ($invalidos as $invalido) {
            $this->withHeaders($ctx['vice']['headers'])
                ->patchJson("/api/supervision/asignaciones/{$ctx['pasante_id']}", ['encargado_nombre' => $invalido])
                ->assertStatus(422)
                ->assertJsonStructure(['errores' => ['encargado_nombre']]);
        }

        $this->withHeaders($ctx['vice']['headers'])
            ->patchJson("/api/supervision/asignaciones/{$ctx['pasante_id']}", ['encargado_nombre' => ['Ana']])
            ->assertStatus(422);

        $this->withHeaders($ctx['vice']['headers'])
            ->patchJson("/api/supervision/asignaciones/{$ctx['pasante_id']}", ['encargado_nombre' => null])
            ->assertStatus(422);

        $this->assertDatabaseHas('pasantes', ['id' => $ctx['pasante_id'], 'encargado_nombre' => 'María López']);

        // Límite exacto: 150 caracteres se acepta
        $this->withHeaders($ctx['vice']['headers'])
            ->patchJson("/api/supervision/asignaciones/{$ctx['pasante_id']}", ['encargado_nombre' => str_repeat('a', 150)])
            ->assertStatus(200);
    }

    public function test_patch_edita_encargado_y_audita_solo_si_cambia(): void
    {
        $ctx = $this->escenarioAsignado('María López');
        AuditoriaUsuario::query()->delete();

        $this->withHeaders($ctx['sup']['headers'])
            ->patchJson("/api/supervision/asignaciones/{$ctx['pasante_id']}", ['encargado_nombre' => 'Lic. José-Luis Pérez'])
            ->assertStatus(403);

        $this->withHeaders($ctx['vice']['headers'])
            ->patchJson("/api/supervision/asignaciones/{$ctx['pasante_id']}", ['encargado_nombre' => 'Lic. José-Luis Pérez'])
            ->assertStatus(200)
            ->assertJsonPath('data.encargado_nombre', 'Lic. José-Luis Pérez')
            ->assertJsonPath('data.encargado', 'Lic. José-Luis Pérez')
            ->assertJsonPath('data.supervisor', 'Juan Herrera')
            ->assertJsonPath('data.empresa', 'CASS');

        $auditoria = AuditoriaUsuario::where('accion', 'actualizar_encargado_empresa')->sole();
        $this->assertSame($ctx['vice']['user']->id, $auditoria->actor_user_id);
        $this->assertSame($ctx['estudiante']->id, $auditoria->objetivo_user_id);
        $this->assertSame(
            ['pasante_id' => $ctx['pasante_id'], 'encargado_nombre' => 'María López'],
            $auditoria->valor_anterior
        );
        $this->assertSame(
            ['pasante_id' => $ctx['pasante_id'], 'encargado_nombre' => 'Lic. José-Luis Pérez'],
            $auditoria->valor_nuevo
        );

        // Mismo valor (tras normalizar): no genera otra auditoría
        $this->withHeaders($ctx['vice']['headers'])
            ->patchJson("/api/supervision/asignaciones/{$ctx['pasante_id']}", ['encargado_nombre' => '  Lic.  José-Luis Pérez '])
            ->assertStatus(200);

        // Corregir otro campo no toca el encargado ni audita
        $this->withHeaders($ctx['vice']['headers'])
            ->patchJson("/api/supervision/asignaciones/{$ctx['pasante_id']}", ['empresa' => 'KCK'])
            ->assertStatus(200)
            ->assertJsonPath('data.encargado_nombre', 'Lic. José-Luis Pérez');

        $this->assertSame(1, AuditoriaUsuario::where('accion', 'actualizar_encargado_empresa')->count());
    }

    public function test_si_la_auditoria_falla_el_cambio_se_guarda_igual(): void
    {
        $ctx = $this->escenarioAsignado('María López');

        // Fuerza un fallo real al escribir la auditoría
        Schema::drop('auditoria_usuarios');

        $this->withHeaders($ctx['vice']['headers'])
            ->patchJson("/api/supervision/asignaciones/{$ctx['pasante_id']}", ['encargado_nombre' => 'Ing. Ana Ramírez'])
            ->assertStatus(200)
            ->assertJsonPath('data.encargado_nombre', 'Ing. Ana Ramírez');

        $this->assertDatabaseHas('pasantes', ['id' => $ctx['pasante_id'], 'encargado_nombre' => 'Ing. Ana Ramírez']);
    }

    public function test_encargado_sin_registrar_es_null_y_nunca_el_supervisor(): void
    {
        $ctx = $this->escenarioAsignado();
        // Dato heredado: asignación anterior a la columna
        Pasante::whereKey($ctx['pasante_id'])->update(['encargado_nombre' => null]);

        $item = $this->withHeaders($ctx['sup']['headers'])
            ->getJson('/api/supervision/estudiantes')
            ->assertStatus(200)
            ->json('data.0');
        $this->assertArrayHasKey('encargado', $item);
        $this->assertNull($item['encargado']);

        $itemVice = $this->withHeaders($ctx['vice']['headers'])
            ->getJson('/api/supervision/estudiantes')
            ->assertStatus(200)
            ->json('data.0');
        $this->assertNull($itemVice['encargado']);
        $this->assertSame('Juan Herrera', $itemVice['supervisor']);

        $this->withHeaders($ctx['sup']['headers'])
            ->getJson("/api/supervision/estudiantes/{$ctx['pasante_id']}")
            ->assertStatus(200)
            ->assertJsonPath('data.encargado', null)
            ->assertJsonPath('data.supervisor', 'Juan Herrera');
    }

    public function test_etag_de_lista_y_expediente_cambia_tras_patch_del_encargado(): void
    {
        $ctx = $this->escenarioAsignado('María López');
        $url = "/api/supervision/estudiantes/{$ctx['pasante_id']}";

        $lista1 = $this->withHeaders($ctx['sup']['headers'])->getJson('/api/supervision/estudiantes')->assertStatus(200);
        $exp1 = $this->withHeaders($ctx['sup']['headers'])->getJson($url)->assertStatus(200);
        $etagLista = (string) $lista1->headers->get('ETag');
        $etagExp = (string) $exp1->headers->get('ETag');
        $this->assertNotSame('', $etagLista);
        $this->assertNotSame('', $etagExp);

        // Sin cambios: 304
        $this->withHeaders($ctx['sup']['headers'] + ['If-None-Match' => $etagLista])
            ->getJson('/api/supervision/estudiantes')
            ->assertStatus(304);

        // El ETag se apoya en pasantes.updated_at (precisión de segundos): avanzamos el reloj
        $this->travel(2)->seconds();

        $this->withHeaders($ctx['vice']['headers'])
            ->patchJson("/api/supervision/asignaciones/{$ctx['pasante_id']}", ['encargado_nombre' => 'Ing. Ana Ramírez'])
            ->assertStatus(200);

        $lista2 = $this->withHeaders($ctx['sup']['headers'] + ['If-None-Match' => $etagLista])
            ->getJson('/api/supervision/estudiantes')
            ->assertStatus(200)
            ->assertJsonPath('data.0.encargado', 'Ing. Ana Ramírez');
        $this->assertNotSame($etagLista, $lista2->headers->get('ETag'));

        $exp2 = $this->withHeaders($ctx['sup']['headers'] + ['If-None-Match' => $etagExp])
            ->getJson($url)
            ->assertStatus(200)
            ->assertJsonPath('data.encargado', 'Ing. Ana Ramírez');
        $this->assertNotSame($etagExp, $exp2->headers->get('ETag'));
    }
}
