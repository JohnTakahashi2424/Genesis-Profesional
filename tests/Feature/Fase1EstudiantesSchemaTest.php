<?php

namespace Tests\Feature;

use App\Models\AccesoExpediente;
use App\Models\AreaPasantia;
use App\Models\Empresa;
use App\Models\Estudiante;
use App\Models\InformeFinal;
use App\Models\Pasante;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class Fase1EstudiantesSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalogo_ocho_areas_cargado_en_migracion_y_estructura_tablas(): void
    {
        $this->assertTrue(Schema::hasTable('areas_pasantia'));
        $this->assertTrue(Schema::hasTable('empresas'));
        $this->assertTrue(Schema::hasTable('accesos_expediente'));
        $this->assertTrue(Schema::hasColumns('pasantes', ['empresa_id', 'area_id', 'area_otro', 'fecha_inicio_pasantia']));
        $this->assertFalse(Schema::hasColumn('pasantes', 'encargado_nombre'));
        $this->assertTrue(Schema::hasColumn('estudiantes', 'condicion'));

        $nombres = AreaPasantia::orderBy('orden')->pluck('nombre')->all();
        $this->assertSame([
            'Frontend',
            'Backend',
            'Full Stack',
            'UX/UI',
            'QA',
            'Redes',
            'Ciberseguridad',
            'Infraestructura',
        ], $nombres);
    }

    public function test_estudiante_condicion_solo_permite_estudiante_o_egresado_y_empresa_es_unica(): void
    {
        $est = Estudiante::create([
            'codigo_estudiante' => 'SMF1001',
            'nombres' => 'Dallana',
            'apellidos' => 'Campos',
            'correo_secundario' => 'dallana.f1@ugb.edu.sv',
            'es_estudiante_activo' => false,
            'condicion' => 'egresado',
        ]);
        $this->assertSame('egresado', $est->condicion);

        $est->condicion = 'estudiante';
        $est->save();
        $this->assertSame('estudiante', $est->fresh()->condicion);

        $est->condicion = null;
        $est->save();
        $this->assertNull($est->fresh()->condicion);

        $this->expectException(\InvalidArgumentException::class);
        $est->condicion = 'graduado_invalido';
        $est->save();
    }

    public function test_empresas_nombre_normalizado_unico_y_accesos_expediente(): void
    {
        $empresa = Empresa::create(['nombre' => 'Empresas   CASS']);
        $this->assertSame('Empresas CASS', $empresa->nombre);
        $this->assertSame('empresas cass', $empresa->nombre_normalizado);

        try {
            DB::transaction(fn () => Empresa::create(['nombre' => 'EMPRESAS CASS']));
            $this->fail('Debió rechazar empresa duplicada por nombre_normalizado');
        } catch (QueryException $e) {
            $this->assertNotEmpty($e->getMessage());
        }

        $sup = User::create([
            'nombres' => 'Juan',
            'apellidos' => 'Herrera',
            'correo_institucional' => 'juan.f1@ugb.edu.sv',
            'password' => Hash::make('Clave123#'),
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);
        $alum = User::create([
            'nombres' => 'Ana',
            'apellidos' => 'Lopez',
            'correo_institucional' => 'ana.f1@ugb.edu.sv',
            'password' => Hash::make('Clave123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        $areaBackend = AreaPasantia::where('codigo', 'backend')->firstOrFail();

        $pasante = Pasante::create([
            'user_id' => $alum->id,
            'supervisor_id' => $sup->id,
            'empresa_id' => $empresa->id,
            'area_id' => $areaBackend->id,
            'fecha_inicio_pasantia' => '2026-06-01',
            'area' => 'Sistemas',
            'tipo_pasantia' => 'interna',
            'estado' => 'en_proceso',
        ]);

        $acceso = AccesoExpediente::create([
            'user_id' => $sup->id,
            'pasante_id' => $pasante->id,
            'ip' => '127.0.0.1',
            'user_agent' => 'PHPUnit',
            'created_at' => now(),
        ]);

        $this->assertSame($areaBackend->id, $pasante->areaPasantia?->id);
        $this->assertSame('2026-06-01', $pasante->fecha_inicio_pasantia?->format('Y-m-d'));
        $this->assertSame($empresa->id, $pasante->empresa?->id);
        $this->assertDatabaseHas('accesos_expediente', ['id' => $acceso->id, 'pasante_id' => $pasante->id]);
    }

    public function test_empresas_proponer_agrupa_similares_en_solo_lectura_y_no_une_dudosos(): void
    {
        $u1 = User::create([
            'nombres' => 'Pasante',
            'apellidos' => 'Uno',
            'correo_institucional' => 'p1.f1@ugb.edu.sv',
            'password' => Hash::make('Clave123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);
        $u2 = User::create([
            'nombres' => 'Pasante',
            'apellidos' => 'Dos',
            'correo_institucional' => 'p2.f1@ugb.edu.sv',
            'password' => Hash::make('Clave123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);
        $u3 = User::create([
            'nombres' => 'Pasante',
            'apellidos' => 'Tres',
            'correo_institucional' => 'p3.f1@ugb.edu.sv',
            'password' => Hash::make('Clave123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        $p1 = Pasante::create(['user_id' => $u1->id, 'area' => 'Sistemas', 'tipo_pasantia' => 'interna', 'estado' => 'en_proceso']);
        $p2 = Pasante::create(['user_id' => $u2->id, 'area' => 'Sistemas', 'tipo_pasantia' => 'interna', 'estado' => 'en_proceso']);
        $p3 = Pasante::create(['user_id' => $u3->id, 'area' => 'Sistemas', 'tipo_pasantia' => 'interna', 'estado' => 'en_proceso']);

        // P1: "Empresas CASS" y "cass" se agrupan claramente como CASS
        InformeFinal::create([
            'user_id' => $u1->id, 'pasante_id' => $p1->id, 'nombre_pasante' => 'Pasante Uno',
            'institucion' => 'Empresas CASS', 'presentacion' => 'P', 'generalidades' => 'G',
            'procedimiento_pasantia' => 'PP', 'descripcion_empresa' => 'DE', 'descripcion_pasantia' => 'DP', 'estado' => 'Enviado',
        ]);
        InformeFinal::create([
            'user_id' => $u1->id, 'pasante_id' => $p1->id, 'nombre_pasante' => 'Pasante Uno',
            'institucion' => 'cass', 'presentacion' => 'P', 'generalidades' => 'G',
            'procedimiento_pasantia' => 'PP', 'descripcion_empresa' => 'DE', 'descripcion_pasantia' => 'DP', 'estado' => 'Enviado',
        ]);

        // P2 y P3: nombres parecidos dudosos ("TechCorp" vs "TechCop") NO deben unirse ni crearse solos
        InformeFinal::create([
            'user_id' => $u2->id, 'pasante_id' => $p2->id, 'nombre_pasante' => 'Pasante Dos',
            'institucion' => 'TechCorp', 'presentacion' => 'P', 'generalidades' => 'G',
            'procedimiento_pasantia' => 'PP', 'descripcion_empresa' => 'DE', 'descripcion_pasantia' => 'DP', 'estado' => 'Enviado',
        ]);
        InformeFinal::create([
            'user_id' => $u3->id, 'pasante_id' => $p3->id, 'nombre_pasante' => 'Pasante Tres',
            'institucion' => 'TechCop', 'presentacion' => 'P', 'generalidades' => 'G',
            'procedimiento_pasantia' => 'PP', 'descripcion_empresa' => 'DE', 'descripcion_pasantia' => 'DP', 'estado' => 'Enviado',
        ]);

        // P4: grupo inequívoco con una sola escritura
        $u4 = User::create([
            'nombres' => 'Pasante',
            'apellidos' => 'Cuatro',
            'correo_institucional' => 'p4.f1@ugb.edu.sv',
            'password' => Hash::make('Clave123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);
        $p4 = Pasante::create(['user_id' => $u4->id, 'area' => 'Sistemas', 'tipo_pasantia' => 'interna', 'estado' => 'en_proceso']);
        InformeFinal::create([
            'user_id' => $u4->id, 'pasante_id' => $p4->id, 'nombre_pasante' => 'Pasante Cuatro',
            'institucion' => 'KCK', 'presentacion' => 'P', 'generalidades' => 'G',
            'procedimiento_pasantia' => 'PP', 'descripcion_empresa' => 'DE', 'descripcion_pasantia' => 'DP', 'estado' => 'Enviado',
        ]);

        // Ejecución por defecto = solo lectura; grupos con nombres escritos distinto ("Empresas CASS" y "cass") son DUDOSOS (#1)
        $this->artisan('empresas:proponer')
            ->expectsOutputToContain('Modo solo lectura')
            ->expectsOutputToContain('#1 [DUDOSO')
            ->assertExitCode(0);

        $this->assertSame(0, Empresa::count());
        $this->assertNull($p1->fresh()->empresa_id);

        // Con --aplicar sin --confirmar: crea solo la inequívoca (#2 KCK) y NO toca los grupos dudosos (#1, #3, #4)
        $this->artisan('empresas:proponer', ['--aplicar' => true])
            ->assertExitCode(0);

        $this->assertSame(1, Empresa::count());
        $this->assertDatabaseHas('empresas', ['nombre_normalizado' => 'kck']);
        $this->assertNotNull($p4->fresh()->empresa_id);
        $this->assertNull($p1->fresh()->empresa_id);
        $this->assertNull($p2->fresh()->empresa_id);
        $this->assertNull($p3->fresh()->empresa_id);

        // Con confirmación explícita --confirmar=1 --nombre="CASS": se crea "CASS" y se vincula p1
        $this->artisan('empresas:proponer', [
            '--aplicar' => true,
            '--confirmar' => ['1'],
            '--nombre' => 'CASS',
        ])->assertExitCode(0);

        $this->assertSame(2, Empresa::count());
        $this->assertDatabaseHas('empresas', ['nombre' => 'CASS', 'nombre_normalizado' => 'cass']);
        $this->assertNotNull($p1->fresh()->empresa_id);

        // despliegue:verificar pasa en verde
        $this->artisan('despliegue:verificar')->assertExitCode(0);
    }
}
