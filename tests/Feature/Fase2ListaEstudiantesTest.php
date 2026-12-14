<?php

namespace Tests\Feature;

use App\Models\AreaPasantia;
use App\Models\AsignacionSupervision;
use App\Models\CurriculumVitae;
use App\Models\Empresa;
use App\Models\Estudiante;
use App\Models\FotoPerfil;
use App\Models\InformeFinal;
use App\Models\Pasante;
use App\Models\PersonalAdministrativo;
use App\Models\Reporte;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Fase2ListaEstudiantesTest extends TestCase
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

    private function crearPasanteConContexto(
        string $codigo,
        string $nombres,
        string $apellidos,
        ?int $supervisorId,
        string $pasanteEstado = 'en_proceso',
        ?Empresa $empresa = null,
        ?int $areaId = null,
        ?string $areaOtro = null,
        ?string $fechaInicioPasantia = null,
        string $asignacionEstado = 'activa'
    ): array {
        $correo = strtolower($codigo).'@ugb.edu.sv';

        $est = Estudiante::create([
            'codigo_estudiante' => $codigo,
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'genero' => 'M',
            'estado_civil' => 'Soltero',
            'dui' => '00000000-'.substr($codigo, -1),
            'direccion' => 'San Miguel',
            'fecha_nacimiento' => '2001-01-15',
            'departamento_nacimiento' => 'San Miguel',
            'municipio_nacimiento' => 'San Miguel',
            'pais' => 'El Salvador',
            'correo_principal' => strtolower($codigo).'@personal.example.com',
            'correo_secundario' => $correo,
            'telefono' => '7000-1111',
            'celular' => '7000-2222',
            'es_estudiante_activo' => true,
            'condicion' => 'estudiante',
            'carrera' => 'Ingeniería en Sistemas',
        ]);

        $user = User::create([
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        $pasante = Pasante::create([
            'user_id' => $user->id,
            'estudiante_id' => $est->id,
            'supervisor_id' => $supervisorId,
            'empresa_id' => $empresa?->id,
            'area_id' => $areaId,
            'area_otro' => $areaOtro,
            'fecha_inicio_pasantia' => $fechaInicioPasantia,
            'area' => 'Ingeniería en Sistemas',
            'tipo_pasantia' => 'Profesional',
            'estado' => $pasanteEstado,
        ]);

        if ($supervisorId !== null) {
            AsignacionSupervision::create([
                'pasante_id' => $pasante->id,
                'supervisor_id' => $supervisorId,
                'asignado_por_id' => $supervisorId,
                'facultad' => 'Facultad de Ciencia y Tecnología',
                'estado' => $asignacionEstado,
                'fecha_asignacion' => now()->subDays(30),
            ]);
        }

        return [
            'user' => $user,
            'estudiante' => $est,
            'pasante' => $pasante,
            'headers' => ['Authorization' => 'Bearer '.JwtService::generarToken($user)],
        ];
    }

    private function crearReporte(array $ctx, string $area, string $estado): Reporte
    {
        return Reporte::create([
            'user_id' => $ctx['user']->id,
            'pasante_id' => $ctx['pasante']->id,
            'area_pasantia' => $area,
            'nombre_pasante' => $ctx['user']->nombres.' '.$ctx['user']->apellidos,
            'mes' => 'Febrero',
            'fecha_inicio' => '2026-02-01',
            'fecha_fin' => '2026-02-28',
            'objetivo' => 'Objetivo de prueba',
            'estado' => $estado,
        ]);
    }

    public function test_catalogos_devuelve_ocho_areas_y_personalizadas_en_filtro_y_rechaza_pasante(): void
    {
        $sup = $this->crearPersonal('sup.cat@ugb.edu.sv', 'supervisor', 'Ana', 'Méndez');
        $pas = $this->crearPasanteConContexto('SMF601', 'Carlos', 'Ruiz', $sup['user']->id, 'en_proceso', null, null, 'DevOps');

        $this->withHeaders($pas['headers'])
            ->getJson('/api/supervision/catalogos')
            ->assertStatus(403);

        $res = $this->withHeaders($sup['headers'])
            ->getJson('/api/supervision/catalogos')
            ->assertStatus(200)
            ->assertJsonPath('exito', true)
            ->assertJsonCount(8, 'data.areas')
            ->assertJsonCount(4, 'data.fases')
            ->assertJsonPath('data.areas_personalizadas', ['DevOps'])
            ->assertJsonCount(9, 'data.areas_filtro');

        $nombresAreas = collect($res->json('data.areas'))->pluck('nombre')->all();
        $this->assertEquals([
            'Frontend',
            'Backend',
            'Full Stack',
            'UX/UI',
            'QA',
            'Redes',
            'Ciberseguridad',
            'Infraestructura',
        ], $nombresAreas);

        $codigosFases = collect($res->json('data.fases'))->pluck('codigo')->all();
        $this->assertSame(['fase_1', 'fase_2', 'fase_3', 'fase_4'], $codigosFases);
    }

    public function test_lista_paginada_filtros_sql_area_asignada_encargado_supervisor_y_fecha_inicio(): void
    {
        $supA = $this->crearPersonal('supa.f2@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $supB = $this->crearPersonal('supb.f2@ugb.edu.sv', 'supervisor', 'Marta', 'Flores');
        $vice = $this->crearPersonal('vice.f2@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');

        $areaUx = AreaPasantia::where('codigo', 'ux_ui')->firstOrFail();
        $areaCiber = AreaPasantia::where('codigo', 'ciberseguridad')->firstOrFail();
        $areaRedes = AreaPasantia::where('codigo', 'redes')->firstOrFail();

        $empresaCass = Empresa::create(['nombre' => 'CASS', 'nombre_normalizado' => 'cass']);
        $empresaKck = Empresa::create(['nombre' => 'KCK', 'nombre_normalizado' => 'kck']);

        // 1. Fase 1: Inicio (solo reporte borrador, sin area/empresa/fecha => Sin dato)
        $p1 = $this->crearPasanteConContexto('SMF611', 'Ana', 'Alfaro', $supA['user']->id, 'en_proceso');
        $this->crearReporte($p1, 'Frontend', 'Borrador');

        // 2. Fase 2: Proceso (tiene reporte en Backend, pero área asignada en pasantes es UX/UI)
        $p2 = $this->crearPasanteConContexto('SMF612', 'Beatriz', 'Benítez', $supA['user']->id, 'en_proceso', $empresaCass, $areaUx->id, null, '2026-01-10');
        $this->crearReporte($p2, 'Backend', 'Enviado');
        $p2['pasante']->update(['encargado_nombre' => 'Lic. María López']);

        // 3. Fase 3: Informe final con área "Otro" = "DevOps" y base64 en CV
        $p3 = $this->crearPasanteConContexto('SMF613', 'Camila', 'Castro', $supA['user']->id, 'en_proceso', $empresaKck, null, 'DevOps', '2026-02-15');
        $this->crearReporte($p3, 'Backend', 'En revisión');
        InformeFinal::create([
            'user_id' => $p3['user']->id,
            'pasante_id' => $p3['pasante']->id,
            'nombre_pasante' => 'Camila Castro',
            'institucion' => 'KCK',
            'presentacion' => 'P',
            'generalidades' => 'G',
            'procedimiento_pasantia' => 'PP',
            'descripcion_empresa' => 'DE',
            'descripcion_pasantia' => 'DP',
            'estado' => 'Enviado',
        ]);

        // 4. Fase 4: Finalizado asignado a otro supervisor (supB)
        $p4 = $this->crearPasanteConContexto('SMF614', 'Daniel', 'Domínguez', $supB['user']->id, 'completada', $empresaCass, $areaRedes->id, null, '2026-03-01');
        $this->crearReporte($p4, 'Redes', 'Aprobado');

        // 5. No asignado y asignación inactiva: nunca aparecen en /supervision/estudiantes
        $this->crearPasanteConContexto('SMF615', 'Esteban', 'NoAsignado', null, 'en_proceso', $empresaCass, $areaCiber->id, null, '2026-03-01');
        $this->crearPasanteConContexto('SMF616', 'Fabiola', 'Inactiva', $supA['user']->id, 'en_proceso', $empresaCass, $areaCiber->id, null, '2026-03-01', 'inactiva');

        FotoPerfil::create([
            'user_id' => $p2['user']->id,
            'mime' => 'image/webp',
            'contenido' => 'webpbytes',
            'tamano' => 9,
            'ancho' => 10,
            'alto' => 10,
            'hash' => 'abcdef1234567890abcdef',
        ]);
        CurriculumVitae::create([
            'usuario_id' => $p3['user']->id,
            'titulo_cv' => 'CV Camila',
            'nombre_completo' => 'Camila Castro',
            'foto_url' => 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAAB',
            'estado' => 'activo',
        ]);

        // Paginación SQL para supA: page=1&per_page=2 => 2 ítems
        $resPag1 = $this->withHeaders($supA['headers'])
            ->getJson('/api/supervision/estudiantes?page=1&per_page=2')
            ->assertStatus(200)
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.total_asignados', 3)
            ->assertJsonPath('meta.total_filtrado', 3)
            ->assertJsonPath('meta.pagina', 1)
            ->assertJsonPath('meta.por_pagina', 2)
            ->assertJsonPath('meta.ultima_pagina', 2);

        $item0 = $resPag1->json('data.0');
        $item1 = $resPag1->json('data.1');
        $this->assertSame('Ana Alfaro', $item0['nombre']);
        $this->assertSame('Sin dato', $item0['area']); // No toma reporte borrador ni area de reportes
        $this->assertSame('fase_1', $item0['fase']['codigo']);
        $this->assertSame('Sin dato', $item0['empresa']);
        // Encargado = persona de la empresa; sin registrar es null y nunca el supervisor
        $this->assertArrayHasKey('encargado', $item0);
        $this->assertNull($item0['encargado']);
        $this->assertNull($item0['fecha_inicio']);
        $this->assertNull($item0['foto_url']);
        $this->assertArrayNotHasKey('supervisor', $item0);
        $this->assertArrayNotHasKey('telefono', $item0);
        $this->assertArrayNotHasKey('dui', $item0);

        $this->assertSame('Beatriz Benítez', $item1['nombre']);
        $this->assertSame('UX/UI', $item1['area']); // Viene de area_id, no del reporte ('Backend')
        $this->assertSame('fase_2', $item1['fase']['codigo']);
        $this->assertSame('CASS', $item1['empresa']);
        $this->assertSame('Lic. María López', $item1['encargado']);
        $this->assertSame('2026-01-10', $item1['fecha_inicio']); // Fecha de pasantes.fecha_inicio_pasantia
        $this->assertSame('/api/supervision/estudiantes/'.$p2['pasante']->id.'/foto?v=abcdef123456', $item1['foto_url']);

        // Página 2
        $resPag2 = $this->withHeaders($supA['headers'])
            ->getJson('/api/supervision/estudiantes?page=2&per_page=2')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $item2 = $resPag2->json('data.0');
        $this->assertSame('Camila Castro', $item2['nombre']);
        $this->assertSame('DevOps', $item2['area']); // area_otro
        $this->assertSame('fase_3', $item2['fase']['codigo']);
        $this->assertSame('2026-02-15', $item2['fecha_inicio']);
        $this->assertStringStartsWith('/api/supervision/estudiantes/'.$p3['pasante']->id.'/foto?v=', (string) $item2['foto_url']);
        $this->assertStringNotContainsString('data:image', (string) $item2['foto_url']);

        // Filtros SQL: catálogo y área "Otro" (DevOps), y fase
        $this->withHeaders($supA['headers'])
            ->getJson('/api/supervision/estudiantes?area=UX/UI')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.pasante_id', $p2['pasante']->id);

        $this->withHeaders($supA['headers'])
            ->getJson('/api/supervision/estudiantes?area=DevOps')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.pasante_id', $p3['pasante']->id);

        $this->withHeaders($supA['headers'])
            ->getJson('/api/supervision/estudiantes?fase=fase_3')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.pasante_id', $p3['pasante']->id);

        // Búsqueda por supervisor/encargado y escape de % LIKE
        $this->withHeaders($vice['headers'])
            ->getJson('/api/supervision/estudiantes?search='.urlencode('Marta Flores'))
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.pasante_id', $p4['pasante']->id)
            ->assertJsonPath('data.0.supervisor', 'Marta Flores')
            ->assertJsonPath('data.0.encargado', null);

        $this->withHeaders($supA['headers'])
            ->getJson('/api/supervision/estudiantes?search='.urlencode('%'))
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        // Permisos y validaciones 403 / 422
        $this->withHeaders($supA['headers'])
            ->getJson('/api/supervision/estudiantes?supervisor_id='.$supB['user']->id)
            ->assertStatus(403);

        $this->withHeaders($supA['headers'])
            ->getJson('/api/supervision/estudiantes?per_page=51')
            ->assertStatus(422);

        $this->withHeaders($supA['headers'])
            ->getJson('/api/supervision/estudiantes?area=Inexistente')
            ->assertStatus(422);

        $this->withHeaders($supA['headers'])
            ->getJson('/api/supervision/estudiantes?fase=fase_99')
            ->assertStatus(422);

        // Vicedecano ve los 4 asignados y puede filtrar por supervisor_id
        $resVice = $this->withHeaders($vice['headers'])
            ->getJson('/api/supervision/estudiantes')
            ->assertStatus(200)
            ->assertJsonPath('meta.total_asignados', 4)
            ->assertJsonPath('meta.total_filtrado', 4);

        $this->assertArrayHasKey('supervisor', $resVice->json('data.0'));

        $this->withHeaders($vice['headers'])
            ->getJson('/api/supervision/estudiantes?supervisor_id='.$supB['user']->id.'&fase=fase_4')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.total_asignados', 4)
            ->assertJsonPath('meta.total_filtrado', 1)
            ->assertJsonPath('data.0.pasante_id', $p4['pasante']->id)
            ->assertJsonPath('data.0.encargado', null)
            ->assertJsonPath('data.0.supervisor', 'Marta Flores');
    }

    public function test_etag_devuelve_304_cuando_coincide_if_none_match(): void
    {
        $sup = $this->crearPersonal('sup.etag@ugb.edu.sv', 'supervisor', 'Carlos', 'Vega');
        $this->crearPasanteConContexto('SMF630', 'Lucía', 'Mejía', $sup['user']->id);

        $res1 = $this->withHeaders($sup['headers'])
            ->getJson('/api/supervision/estudiantes')
            ->assertStatus(200);

        $etag = $res1->headers->get('ETag');
        $this->assertNotEmpty($etag);

        $cacheControl = strtolower((string) $res1->headers->get('Cache-Control'));
        $this->assertStringContainsString('private', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertStringNotContainsString('no-store', $cacheControl);

        $this->withHeaders(array_merge($sup['headers'], [
            'If-None-Match' => $etag,
        ]))
            ->getJson('/api/supervision/estudiantes')
            ->assertStatus(304)
            ->assertHeader('ETag', $etag);

        $res2 = $this->withHeaders(array_merge($sup['headers'], [
            'If-None-Match' => $etag,
        ]))
            ->getJson('/api/supervision/estudiantes?search=nadie')
            ->assertStatus(200);

        $this->assertNotSame($etag, $res2->headers->get('ETag'));
    }
}
