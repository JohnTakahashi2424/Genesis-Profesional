<?php

namespace Tests\Feature;

use App\Models\AreaPasantia;
use App\Models\AsignacionSupervision;
use App\Models\Empresa;
use App\Models\Estudiante;
use App\Models\Notificacion;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Fase2AsignacionVicedecanoTest extends TestCase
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

    private function crearUsuarioEstudiante(
        string $codigo,
        string $nombres,
        string $apellidos,
        string $rol = 'estudiante',
        string $estado = 'activo'
    ): array {
        $correo = strtolower($codigo).'@ugb.edu.sv';

        $est = Estudiante::create([
            'codigo_estudiante' => $codigo,
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_secundario' => $correo,
            'es_estudiante_activo' => $estado === 'activo',
            'condicion' => 'estudiante',
            'carrera' => 'Ingeniería en Sistemas y Redes Informáticas',
        ]);

        $user = User::create([
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => $rol,
            'estado' => $estado,
        ]);

        return [
            'user' => $user,
            'estudiante' => $est,
            'headers' => ['Authorization' => 'Bearer '.JwtService::generarToken($user)],
        ];
    }

    public function test_pasantes_asignacion_lista_activos_sin_ficha_sin_escribir_y_sugerencias_empresas(): void
    {
        $vice = $this->crearPersonal('vice.asig@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $sup = $this->crearPersonal('sup.asig@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');

        $uSinFicha = $this->crearUsuarioEstudiante('SMA001', 'Karla', 'Gómez', 'estudiante', 'activo');
        $uRolPasante = $this->crearUsuarioEstudiante('SMA002', 'Luis', 'Morales', 'pasante', 'activo');
        $uInactivo = $this->crearUsuarioEstudiante('SMA003', 'Pedro', 'Inactivo', 'estudiante', 'inactivo');

        Empresa::create(['nombre' => 'CASS', 'nombre_normalizado' => 'cass']);
        Empresa::create(['nombre' => 'Casino Tech', 'nombre_normalizado' => 'casino tech']);
        Empresa::create(['nombre' => 'KCK', 'nombre_normalizado' => 'kck']);

        $this->withHeaders($sup['headers'])->getJson('/api/supervision/pasantes-asignacion')->assertStatus(403);
        $this->withHeaders($sup['headers'])->getJson('/api/supervision/empresas?search=ca')->assertStatus(403);
        $this->withHeaders($uSinFicha['headers'])->getJson('/api/supervision/empresas')->assertStatus(403);

        $this->assertDatabaseCount('pasantes', 0);

        $resLista = $this->withHeaders($vice['headers'])
            ->getJson('/api/supervision/pasantes-asignacion')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');

        $this->assertDatabaseCount('pasantes', 0);

        $userIdsDevueltos = collect($resLista->json('data'))->pluck('user_id')->all();
        $this->assertContains($uSinFicha['user']->id, $userIdsDevueltos);
        $this->assertContains($uRolPasante['user']->id, $userIdsDevueltos);
        $this->assertNotContains($uInactivo['user']->id, $userIdsDevueltos);

        $resEmp = $this->withHeaders($vice['headers'])
            ->getJson('/api/supervision/empresas?search=cas')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');

        $nombresEmp = collect($resEmp->json('data'))->pluck('nombre')->all();
        $this->assertSame(['Casino Tech', 'CASS'], $nombresEmp);
    }

    public function test_pasantes_asignacion_busqueda_filtro_y_paginacion_sql(): void
    {
        $vice = $this->crearPersonal('vice.pag@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $sup = $this->crearPersonal('sup.pag@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $areaBackend = AreaPasantia::where('codigo', 'backend')->firstOrFail();

        $estudiantes = [];
        for ($i = 1; $i <= 5; $i++) {
            $estudiantes[] = $this->crearUsuarioEstudiante("SMP00{$i}", "Alumno{$i}", "Apellido{$i}");
        }

        // Asignar los primeros 2 (quedarán 3 sin asignar y 2 asignados)
        foreach ([0, 1] as $idx) {
            $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
                'user_id' => $estudiantes[$idx]['user']->id,
                'supervisor_id' => $sup['user']->id,
                'area_id' => $areaBackend->id,
                'empresa' => $idx === 0 ? 'Empresa Alfa' : 'Empresa Beta',
                'encargado_nombre' => 'Ing. Ana Ramírez',
                'fecha_inicio' => '2026-06-01',
            ])->assertStatus(200);
        }

        // per_page > 20 y filtro inválido => 422
        $this->withHeaders($vice['headers'])->getJson('/api/supervision/pasantes-asignacion?per_page=21')->assertStatus(422);
        $this->withHeaders($vice['headers'])->getJson('/api/supervision/pasantes-asignacion?filtro=invalido')->assertStatus(422);

        // Paginación SQL: 2 por página (total 5 -> 3 páginas; sin asignar van primero)
        $resP1 = $this->withHeaders($vice['headers'])
            ->getJson('/api/supervision/pasantes-asignacion?page=1&per_page=2')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 5)
            ->assertJsonPath('meta.pagina', 1)
            ->assertJsonPath('meta.por_pagina', 2)
            ->assertJsonPath('meta.ultima_pagina', 3)
            ->assertJsonPath('meta.total_general', 5)
            ->assertJsonPath('meta.total_sin_asignar', 3)
            ->assertJsonPath('meta.total_asignados', 2);

        $this->assertNull($resP1->json('data.0.supervisor_id'));

        $this->withHeaders($vice['headers'])
            ->getJson('/api/supervision/pasantes-asignacion?page=3&per_page=2')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        // Filtro SQL sin_asignar / asignados
        $this->withHeaders($vice['headers'])
            ->getJson('/api/supervision/pasantes-asignacion?filtro=sin_asignar')
            ->assertStatus(200)
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('meta.total', 3);

        $this->withHeaders($vice['headers'])
            ->getJson('/api/supervision/pasantes-asignacion?filtro=asignados')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total', 2);

        // Búsqueda SQL por nombre, carnet o empresa
        $this->withHeaders($vice['headers'])
            ->getJson('/api/supervision/pasantes-asignacion?search=Empresa+Beta')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user_id', $estudiantes[1]['user']->id);

        $this->withHeaders($vice['headers'])
            ->getJson('/api/supervision/pasantes-asignacion?search=SMP004')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.user_id', $estudiantes[3]['user']->id);
    }

    public function test_asignar_con_area_del_catalogo_guarda_area_id(): void
    {
        $vice = $this->crearPersonal('vice.cat@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $sup = $this->crearPersonal('sup.cat2@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $est = $this->crearUsuarioEstudiante('SMA101', 'Dallana', 'Campos');
        $areaBackend = AreaPasantia::where('codigo', 'backend')->firstOrFail();

        $res = $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $est['user']->id,
            'supervisor_id' => $sup['user']->id,
            'area_id' => $areaBackend->id,
            'empresa' => 'CASS',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-01',
        ])->assertStatus(200)
            ->assertJsonPath('data.area', 'Backend');

        $pasanteId = (int) $res->json('data.pasante_id');
        $this->assertDatabaseHas('pasantes', [
            'id' => $pasanteId,
            'area_id' => $areaBackend->id,
            'area_otro' => null,
        ]);
    }

    public function test_asignar_con_area_otro_normaliza_convierte_a_catalogo_y_agrupa_filtro(): void
    {
        $vice = $this->crearPersonal('vice.otro@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $sup = $this->crearPersonal('sup.otro@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');

        $estCoincide = $this->crearUsuarioEstudiante('SMA111', 'Lucas', 'Paz');
        $estCustom1 = $this->crearUsuarioEstudiante('SMA112', 'Marta', 'Luna');
        $estCustom2 = $this->crearUsuarioEstudiante('SMA113', 'Sofía', 'Sol');

        $areaBackend = AreaPasantia::where('codigo', 'backend')->firstOrFail();

        // Escribir "  BaCkEnD  " en area_otro debe guardar el area_id del catálogo y area_otro = null
        $resCoincide = $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $estCoincide['user']->id,
            'supervisor_id' => $sup['user']->id,
            'area_otro' => '  BaCkEnD  ',
            'empresa' => 'CASS',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-01',
        ])->assertStatus(200)
            ->assertJsonPath('data.area', 'Backend');

        $this->assertDatabaseHas('pasantes', [
            'id' => (int) $resCoincide->json('data.pasante_id'),
            'area_id' => $areaBackend->id,
            'area_otro' => null,
        ]);

        // Dos variantes con distintos espacios y mayúsculas se guardan normalizadas y se agrupan en 1 filtro
        $resC1 = $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $estCustom1['user']->id,
            'supervisor_id' => $sup['user']->id,
            'area_otro' => '  ciencia   de  datos ',
            'empresa' => 'KCK',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-05',
        ])->assertStatus(200)
            ->assertJsonPath('data.area', 'ciencia de datos');

        $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $estCustom2['user']->id,
            'supervisor_id' => $sup['user']->id,
            'area_otro' => 'CIENCIA DE DATOS',
            'empresa' => 'KCK',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-06',
        ])->assertStatus(200)
            ->assertJsonPath('data.area', 'CIENCIA DE DATOS');

        $this->assertDatabaseHas('pasantes', [
            'id' => (int) $resC1->json('data.pasante_id'),
            'area_id' => null,
            'area_otro' => 'ciencia de datos',
        ]);

        // En el catálogo de filtros deben agruparse en UNA sola opción (9 en total: 8 catálogo + 1 agrupada)
        $resCatalogos = $this->withHeaders($sup['headers'])
            ->getJson('/api/supervision/catalogos')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data.areas_personalizadas')
            ->assertJsonCount(9, 'data.areas_filtro');

        $this->assertSame('CIENCIA DE DATOS', $resCatalogos->json('data.areas_personalizadas.0'));

        // Al filtrar por esa área sin importar espacios ni mayúsculas devuelve ambos pasantes
        $this->withHeaders($sup['headers'])
            ->getJson('/api/supervision/estudiantes?area='.urlencode('  Ciencia   de Datos '))
            ->assertStatus(200)
            ->assertJsonCount(2, 'data');
    }

    public function test_asignar_rechaza_422_si_envia_ambas_areas(): void
    {
        $vice = $this->crearPersonal('vice.ambas@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $sup = $this->crearPersonal('sup.ambas@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $est = $this->crearUsuarioEstudiante('SMA121', 'Dallana', 'Campos');
        $areaBackend = AreaPasantia::where('codigo', 'backend')->firstOrFail();

        $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $est['user']->id,
            'supervisor_id' => $sup['user']->id,
            'area_id' => $areaBackend->id,
            'area_otro' => 'Robótica',
            'empresa' => 'CASS',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-01',
        ])->assertStatus(422);
    }

    public function test_asignar_rechaza_422_si_no_envia_area(): void
    {
        $vice = $this->crearPersonal('vice.ninguna@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $sup = $this->crearPersonal('sup.ninguna@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $est = $this->crearUsuarioEstudiante('SMA131', 'Dallana', 'Campos');

        $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $est['user']->id,
            'supervisor_id' => $sup['user']->id,
            'empresa' => 'CASS',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-01',
        ])->assertStatus(422);
    }

    public function test_asignar_crea_empresa_nueva_y_reutiliza_existente_por_nombre_normalizado(): void
    {
        $vice = $this->crearPersonal('vice.emp@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $sup = $this->crearPersonal('sup.emp@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $est1 = $this->crearUsuarioEstudiante('SMA141', 'Dallana', 'Campos');
        $est2 = $this->crearUsuarioEstudiante('SMA142', 'Diego', 'Rivas');
        $areaBackend = AreaPasantia::where('codigo', 'backend')->firstOrFail();

        Empresa::create(['nombre' => 'CASS', 'nombre_normalizado' => 'cass']);

        // Empresa existente escrita distinto ("  cass  ") reutiliza "CASS"
        $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $est1['user']->id,
            'supervisor_id' => $sup['user']->id,
            'area_id' => $areaBackend->id,
            'empresa' => '  cass  ',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-01',
        ])->assertStatus(200)
            ->assertJsonPath('data.empresa', 'CASS');

        $this->assertDatabaseCount('empresas', 1);

        // Empresa nueva se crea en BD
        $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $est2['user']->id,
            'supervisor_id' => $sup['user']->id,
            'area_id' => $areaBackend->id,
            'empresa' => 'Banco Agrícola',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-01',
        ])->assertStatus(200)
            ->assertJsonPath('data.empresa', 'Banco Agrícola');

        $this->assertDatabaseCount('empresas', 2);
    }

    public function test_asignar_rechaza_422_fecha_inicio_fuera_de_rango(): void
    {
        $vice = $this->crearPersonal('vice.fec@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $sup = $this->crearPersonal('sup.fec@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $est = $this->crearUsuarioEstudiante('SMA151', 'Dallana', 'Campos');
        $areaBackend = AreaPasantia::where('codigo', 'backend')->firstOrFail();

        $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $est['user']->id,
            'supervisor_id' => $sup['user']->id,
            'area_id' => $areaBackend->id,
            'empresa' => 'CASS',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '1999-12-31',
        ])->assertStatus(422);

        $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $est['user']->id,
            'supervisor_id' => $sup['user']->id,
            'area_id' => $areaBackend->id,
            'empresa' => 'CASS',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => now()->addYears(2)->toDateString(),
        ])->assertStatus(422);
    }

    public function test_asignar_rechaza_422_usuario_no_pasante_o_inactivo(): void
    {
        $vice = $this->crearPersonal('vice.nopas@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $supA = $this->crearPersonal('supa.nopas@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $supB = $this->crearPersonal('supb.nopas@ugb.edu.sv', 'supervisor', 'Marta', 'Flores');
        $estInactivo = $this->crearUsuarioEstudiante('SMA161', 'Nora', 'Inactiva', 'estudiante', 'inactivo');
        $areaBackend = AreaPasantia::where('codigo', 'backend')->firstOrFail();

        $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $supB['user']->id,
            'supervisor_id' => $supA['user']->id,
            'area_id' => $areaBackend->id,
            'empresa' => 'CASS',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-01',
        ])->assertStatus(422);

        $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $estInactivo['user']->id,
            'supervisor_id' => $supA['user']->id,
            'area_id' => $areaBackend->id,
            'empresa' => 'CASS',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-01',
        ])->assertStatus(422);
    }

    public function test_asignar_rechaza_422_supervisor_inactivo(): void
    {
        $vice = $this->crearPersonal('vice.supina@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $supUserInactivo = $this->crearPersonal('sup.ina1@ugb.edu.sv', 'supervisor', 'Sup', 'UserInactivo', 'inactivo', 'activo');
        $supPersInactivo = $this->crearPersonal('sup.ina2@ugb.edu.sv', 'supervisor', 'Sup', 'PersInactivo', 'activo', 'inactivo');
        $est = $this->crearUsuarioEstudiante('SMA171', 'Dallana', 'Campos');
        $areaBackend = AreaPasantia::where('codigo', 'backend')->firstOrFail();

        $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $est['user']->id,
            'supervisor_id' => $supUserInactivo['user']->id,
            'area_id' => $areaBackend->id,
            'empresa' => 'CASS',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-01',
        ])->assertStatus(422);

        $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $est['user']->id,
            'supervisor_id' => $supPersInactivo['user']->id,
            'area_id' => $areaBackend->id,
            'empresa' => 'CASS',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-01',
        ])->assertStatus(422);
    }

    public function test_solo_vicedecano_puede_asignar_y_editar_asignacion(): void
    {
        $vice = $this->crearPersonal('vice.ed@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $sup = $this->crearPersonal('sup.ed@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $est = $this->crearUsuarioEstudiante('SMA181', 'Dallana', 'Campos');
        $areaBackend = AreaPasantia::where('codigo', 'backend')->firstOrFail();
        $areaQa = AreaPasantia::where('codigo', 'qa')->firstOrFail();

        $this->withHeaders($sup['headers'])->postJson('/api/supervision/asignar', [])->assertStatus(403);
        $this->withHeaders($est['headers'])->postJson('/api/supervision/asignar', [])->assertStatus(403);

        $res = $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $est['user']->id,
            'supervisor_id' => $sup['user']->id,
            'area_id' => $areaBackend->id,
            'empresa' => 'CASS',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-01',
        ])->assertStatus(200);

        $pasanteId = (int) $res->json('data.pasante_id');

        $this->withHeaders($sup['headers'])
            ->patchJson("/api/supervision/asignaciones/{$pasanteId}", ['empresa' => 'KCK'])
            ->assertStatus(403);
        $this->withHeaders($est['headers'])
            ->patchJson("/api/supervision/asignaciones/{$pasanteId}", ['empresa' => 'KCK'])
            ->assertStatus(403);

        $this->withHeaders($vice['headers'])
            ->patchJson("/api/supervision/asignaciones/{$pasanteId}", [
                'area_id' => $areaQa->id,
                'area_otro' => 'QA Custom',
            ])
            ->assertStatus(422);

        $this->withHeaders($vice['headers'])
            ->patchJson("/api/supervision/asignaciones/{$pasanteId}", [
                'area_id' => $areaQa->id,
                'empresa' => 'KCK',
                'fecha_inicio' => '2026-08-01',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.area', 'QA')
            ->assertJsonPath('data.empresa', 'KCK')
            ->assertJsonPath('data.fecha_inicio', '2026-08-01')
            ->assertJsonPath('data.supervisor_id', $sup['user']->id);

        $this->assertEquals(1, AsignacionSupervision::where('pasante_id', $pasanteId)->where('estado', 'activa')->count());
    }

    public function test_supervisor_ve_inmediatamente_al_pasante_en_su_lista_tras_asignacion(): void
    {
        $vice = $this->crearPersonal('vice.vis@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $sup = $this->crearPersonal('sup.vis@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $est = $this->crearUsuarioEstudiante('SMA191', 'Dallana', 'Campos');
        $areaBackend = AreaPasantia::where('codigo', 'backend')->firstOrFail();

        $resAsig = $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $est['user']->id,
            'supervisor_id' => $sup['user']->id,
            'area_id' => $areaBackend->id,
            'empresa' => 'CASS',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-01',
            'observaciones' => 'Asignación inmediata',
        ])->assertStatus(200);

        $pasanteId = (int) $resAsig->json('data.pasante_id');

        $notifSup = Notificacion::where('user_id', $sup['user']->id)->latest('id')->first();
        $this->assertNotNull($notifSup);
        $this->assertStringContainsString('Backend', $notifSup->mensaje);
        $this->assertStringContainsString('CASS', $notifSup->mensaje);
        $this->assertStringContainsString('2026-06-01', $notifSup->mensaje);

        $this->withHeaders($sup['headers'])
            ->getJson('/api/supervision/estudiantes')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.pasante_id', $pasanteId)
            ->assertJsonPath('data.0.nombre', 'Dallana Campos')
            ->assertJsonPath('data.0.area', 'Backend')
            ->assertJsonPath('data.0.empresa', 'CASS')
            ->assertJsonPath('data.0.encargado', 'Ing. Ana Ramírez')
            ->assertJsonPath('data.0.fecha_inicio', '2026-06-01');
    }
}
