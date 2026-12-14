<?php

namespace Tests\Feature;

use App\Models\AreaPasantia;
use App\Models\CurriculumVitae;
use App\Models\Estudiante;
use App\Models\FotoPerfil;
use App\Models\Pasante;
use App\Models\PersonalAdministrativo;
use App\Models\Portafolio;
use App\Models\Reporte;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class Fase6EnVivoYNotificacionesTest extends TestCase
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

    private function crearEstudianteActivo(string $codigo, string $nombres, string $apellidos): array
    {
        $correo = strtolower($codigo).'@ugb.edu.sv';

        $est = Estudiante::create([
            'codigo_estudiante' => $codigo,
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_secundario' => $correo,
            'es_estudiante_activo' => true,
            'condicion' => 'estudiante',
            'carrera' => 'Ingeniería en Sistemas y Redes Informáticas',
        ]);

        $user = User::create([
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        return ['estudiante' => $est, 'user' => $user];
    }

    public function test_etag_ligero_responde_304_sin_consulta_grande_en_las_cuatro_rutas(): void
    {
        $vice = $this->crearPersonal('vice.f6@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $sup = $this->crearPersonal('sup.f6@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $est = $this->crearEstudianteActivo('SMF601', 'Carlos', 'Mendoza');
        $areaBackend = AreaPasantia::where('codigo', 'backend')->firstOrFail();

        $resAsig = $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $est['user']->id,
            'supervisor_id' => $sup['user']->id,
            'area_id' => $areaBackend->id,
            'empresa' => 'CASS',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-01',
        ])->assertStatus(200);

        $pasanteId = (int) $resAsig->json('data.pasante_id');

        $rutasConAserciones = [
            [
                'url' => '/api/supervision/resumen',
                'headers' => $sup['headers'],
                'sql_pesada' => 'pendientes',
                'sql_prohibida_subcadena' => 'total_asignados',
            ],
            [
                'url' => '/api/supervision/resumen',
                'headers' => $vice['headers'],
                'sql_prohibida_subcadena' => 'total_asignados',
            ],
            [
                'url' => '/api/supervision/estudiantes',
                'headers' => $sup['headers'],
                'sql_prohibida_subcadena' => 'tiene_informe_pendiente',
            ],
            [
                'url' => "/api/supervision/estudiantes/{$pasanteId}",
                'headers' => $sup['headers'],
                'sql_prohibida_subcadena' => 'from "portafolios"',
                'sql_prohibida_sqlite' => 'from "portafolios"',
            ],
            [
                'url' => '/api/supervision/pasantes-asignacion?filtro=todos&page=1&per_page=10',
                'headers' => $vice['headers'],
                'sql_prohibida_subcadena' => 'total_general',
            ],
        ];

        foreach ($rutasConAserciones as $cfg) {
            $res200 = $this->withHeaders($cfg['headers'])->getJson($cfg['url'])->assertStatus(200);
            $etag = $res200->headers->get('ETag');
            $this->assertNotEmpty($etag, "Falta ETag en {$cfg['url']}");

            DB::flushQueryLog();
            DB::enableQueryLog();

            $res304 = $this->withHeaders(array_merge($cfg['headers'], ['If-None-Match' => $etag]))
                ->getJson($cfg['url']);

            $queries304 = DB::getQueryLog();
            DB::disableQueryLog();

            $res304->assertStatus(304)->assertHeader('ETag', $etag);

            // Solo JwtMiddleware + 1 consulta escalar ligera (+ acceso ligero en expediente)
            $this->assertLessThanOrEqual(4, count($queries304), "Demasiadas consultas en 304 para {$cfg['url']}");

            $sqlConcat = strtolower(implode("\n", array_column($queries304, 'query')));
            $this->assertStringNotContainsString(
                strtolower($cfg['sql_prohibida_subcadena']),
                $sqlConcat,
                "Se ejecutó consulta pesada durante 304 en {$cfg['url']}"
            );
            $this->assertStringNotContainsString('insert into', $sqlConcat);
        }

        // Si un dato subyacente cambia (ej. nuevo reporte), las 4 rutas invalidan ETag y responden 200
        $resExpAntes = $this->withHeaders($sup['headers'])->getJson("/api/supervision/estudiantes/{$pasanteId}")->assertStatus(200);
        $etagExpAntes = $resExpAntes->headers->get('ETag');

        Reporte::create([
            'user_id' => $est['user']->id,
            'pasante_id' => $pasanteId,
            'area_pasantia' => 'Backend',
            'nombre_pasante' => 'Carlos Mendoza',
            'mes' => 'Junio',
            'fecha_inicio' => '2026-06-01',
            'fecha_fin' => '2026-06-30',
            'objetivo' => 'Desarrollo API',
            'estado' => 'Enviado',
        ]);

        $resExpDespues = $this->withHeaders(array_merge($sup['headers'], ['If-None-Match' => $etagExpAntes]))
            ->getJson("/api/supervision/estudiantes/{$pasanteId}")
            ->assertStatus(200);

        $this->assertNotSame($etagExpAntes, $resExpDespues->headers->get('ETag'));
    }

    public function test_reasignar_y_quitar_devuelven_404_aunque_envie_etag_y_notifican_afectados(): void
    {
        $vice = $this->crearPersonal('vice.not@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $supA = $this->crearPersonal('supa.not@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $supB = $this->crearPersonal('supb.not@ugb.edu.sv', 'supervisor', 'Marta', 'Flores');
        $est = $this->crearEstudianteActivo('SMF602', 'Sofía', 'Ramírez');
        $areaQa = AreaPasantia::where('codigo', 'qa')->firstOrFail();

        // 1. Asignar inicialmente a supA
        $resAsig = $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $est['user']->id,
            'supervisor_id' => $supA['user']->id,
            'area_id' => $areaQa->id,
            'empresa' => 'Apex',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-05',
        ])->assertStatus(200);

        $pasanteId = (int) $resAsig->json('data.pasante_id');

        $this->assertDatabaseHas('notificaciones', [
            'user_id' => $supA['user']->id,
            'titulo' => 'Nuevo pasante asignado',
        ]);

        // supA consulta lista y expediente y obtiene ETags
        $etagListaSupA = $this->withHeaders($supA['headers'])->getJson('/api/supervision/estudiantes')->assertStatus(200)->headers->get('ETag');
        $etagExpSupA = $this->withHeaders($supA['headers'])->getJson("/api/supervision/estudiantes/{$pasanteId}")->assertStatus(200)->headers->get('ETag');
        $etagListaSupB = $this->withHeaders($supB['headers'])->getJson('/api/supervision/estudiantes')->assertStatus(200)->headers->get('ETag');

        // 2. Reasignar de supA -> supB
        $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $est['user']->id,
            'supervisor_id' => $supB['user']->id,
            'area_id' => $areaQa->id,
            'empresa' => 'Apex',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-06-05',
        ])->assertStatus(200);

        // Ambos supervisores recibieron notificación de la reasignación
        $this->assertDatabaseHas('notificaciones', [
            'user_id' => $supA['user']->id,
            'titulo' => 'Pasante reasignado',
        ]);
        $this->assertDatabaseHas('notificaciones', [
            'user_id' => $supB['user']->id,
            'titulo' => 'Nuevo pasante asignado',
        ]);

        // supA ya NO puede ver el expediente (responde 404 incluso enviando el ETag previo)
        $this->withHeaders(array_merge($supA['headers'], ['If-None-Match' => $etagExpSupA]))
            ->getJson("/api/supervision/estudiantes/{$pasanteId}")
            ->assertStatus(404);

        // supA ya no ve al estudiante en su lista (ETag cambia -> 200 vacío)
        $this->withHeaders(array_merge($supA['headers'], ['If-None-Match' => $etagListaSupA]))
            ->getJson('/api/supervision/estudiantes')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data')
            ->assertJsonPath('meta.total_asignados', 0);

        // supB sí ve al nuevo estudiante en su lista sin recargar manualmente
        $this->withHeaders(array_merge($supB['headers'], ['If-None-Match' => $etagListaSupB]))
            ->getJson('/api/supervision/estudiantes')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.pasante_id', $pasanteId);

        // supB abre su expediente correctamente
        $etagExpSupB = $this->withHeaders($supB['headers'])
            ->getJson("/api/supervision/estudiantes/{$pasanteId}")
            ->assertStatus(200)
            ->headers->get('ETag');

        // 3. Quitar asignación de supB
        $this->withHeaders($vice['headers'])
            ->deleteJson("/api/supervision/asignaciones/{$pasanteId}")
            ->assertStatus(200);

        // supB y el estudiante reciben notificación del retiro
        $this->assertDatabaseHas('notificaciones', [
            'user_id' => $supB['user']->id,
            'titulo' => 'Asignación de pasante retirada',
        ]);
        $this->assertDatabaseHas('notificaciones', [
            'user_id' => $est['user']->id,
            'titulo' => 'Asignación de supervisión retirada',
        ]);

        // supB recibe 404 en el expediente abierto incluso con If-None-Match
        $this->withHeaders(array_merge($supB['headers'], ['If-None-Match' => $etagExpSupB]))
            ->getJson("/api/supervision/estudiantes/{$pasanteId}")
            ->assertStatus(404);
    }

    public function test_cv_actualizado_invalida_etag_de_expediente(): void
    {
        $vice = $this->crearPersonal('vice.cvf6@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $sup = $this->crearPersonal('sup.cvf6@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $est = $this->crearEstudianteActivo('SMF603', 'Luis', 'Vega');
        $areaRedes = AreaPasantia::where('codigo', 'redes')->firstOrFail();

        $resAsig = $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $est['user']->id,
            'supervisor_id' => $sup['user']->id,
            'area_id' => $areaRedes->id,
            'empresa' => 'NetCorp',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-07-01',
        ])->assertStatus(200);

        $pasanteId = (int) $resAsig->json('data.pasante_id');

        $etag1 = $this->withHeaders($sup['headers'])
            ->getJson("/api/supervision/estudiantes/{$pasanteId}")
            ->assertStatus(200)
            ->headers->get('ETag');

        CurriculumVitae::create([
            'usuario_id' => $est['user']->id,
            'titulo_cv' => 'Especialista en Redes',
            'sobre_mi' => 'Experiencia en Cisco CCNA.',
            'estado' => 'completo',
        ]);

        $res2 = $this->withHeaders(array_merge($sup['headers'], ['If-None-Match' => $etag1]))
            ->getJson("/api/supervision/estudiantes/{$pasanteId}")
            ->assertStatus(200)
            ->assertJsonPath('data.cv.sobre_mi', 'Experiencia en Cisco CCNA.');

        $this->assertNotSame($etag1, $res2->headers->get('ETag'));
    }

    public function test_editar_y_borrar_cv_portafolio_foto_users_y_empresa_invalida_etags(): void
    {
        $vice = $this->crearPersonal('vice.f6e@ugb.edu.sv', 'vice_decano', 'Elena', 'Castillo');
        $sup = $this->crearPersonal('sup.f6e@ugb.edu.sv', 'supervisor', 'Juan', 'Herrera');
        $est = $this->crearEstudianteActivo('SMF604', 'Valeria', 'Gómez');
        $areaFrontend = AreaPasantia::where('codigo', 'frontend')->firstOrFail();

        $resAsig = $this->withHeaders($vice['headers'])->postJson('/api/supervision/asignar', [
            'user_id' => $est['user']->id,
            'supervisor_id' => $sup['user']->id,
            'area_id' => $areaFrontend->id,
            'empresa' => 'InnovateLab',
            'encargado_nombre' => 'Ing. Ana Ramírez',
            'fecha_inicio' => '2026-07-10',
        ])->assertStatus(200);

        $pasanteId = (int) $resAsig->json('data.pasante_id');

        $cv = CurriculumVitae::create([
            'usuario_id' => $est['user']->id,
            'titulo_cv' => 'Frontend Vue',
            'sobre_mi' => 'Inicial',
            'foto_url' => null,
            'estado' => 'completo',
        ]);

        $portafolio = Portafolio::create([
            'usuario_id' => $est['user']->id,
            'titulo' => 'GitHub',
            'link_portafolio' => 'https://github.com/valeria-dev',
        ]);

        $foto = FotoPerfil::create([
            'user_id' => $est['user']->id,
            'mime' => 'image/webp',
            'contenido' => 'webp-bytes-1',
            'tamano' => 12,
            'ancho' => 64,
            'alto' => 64,
            'hash' => 'hashfoto0001',
        ]);

        // Capturar ETags iniciales de lista y expediente
        $obtenerEtags = function () use ($sup, $pasanteId): array {
            $etagLista = (string) $this->withHeaders($sup['headers'])
                ->getJson('/api/supervision/estudiantes')
                ->assertStatus(200)
                ->headers->get('ETag');
            $etagExp = (string) $this->withHeaders($sup['headers'])
                ->getJson("/api/supervision/estudiantes/{$pasanteId}")
                ->assertStatus(200)
                ->headers->get('ETag');

            return [$etagLista, $etagExp];
        };

        [$l0, $e0] = $obtenerEtags();

        // 1. Editar CV -> cambian tanto expediente como lista
        $this->travel(2)->seconds();
        $cv->update(['sobre_mi' => 'Perfil actualizado en React y Vue']);
        [$l1, $e1] = $obtenerEtags();
        $this->assertNotSame($e0, $e1);
        $this->assertNotSame($l0, $l1);

        // 2. Editar Portafolio -> cambia el expediente
        $this->travel(2)->seconds();
        $portafolio->update(['link_portafolio' => 'https://github.com/valeria-pro']);
        [, $e2] = $obtenerEtags();
        $this->assertNotSame($e1, $e2);

        // 3. Editar hash de fotos_perfil -> cambian expediente y lista (aunque solo cambie hash)
        $foto->update(['hash' => 'hashfoto0002']);
        [$l3, $e3] = $obtenerEtags();
        $this->assertNotSame($e2, $e3);
        $this->assertNotSame($l1, $l3);

        // 4. Editar nombre del pasante y del supervisor en users -> cambian expediente y lista
        $this->travel(2)->seconds();
        $est['user']->update(['nombres' => 'Valeria Sofía']);
        [$l4, $e4] = $obtenerEtags();
        $this->assertNotSame($e3, $e4);
        $this->assertNotSame($l3, $l4);

        $this->travel(2)->seconds();
        $sup['user']->update(['apellidos' => 'Herrera Morales']);
        [$l5, $e5] = $obtenerEtags();
        $this->assertNotSame($e4, $e5);
        $this->assertNotSame($l4, $l5);

        // 5. Borrar filas (portafolio, foto y CV) también invalida los ETags
        $portafolio->delete();
        [, $e6] = $obtenerEtags();
        $this->assertNotSame($e5, $e6);

        $foto->delete();
        [$l7, $e7] = $obtenerEtags();
        $this->assertNotSame($e6, $e7);
        $this->assertNotSame($l5, $l7);

        $cv->delete();
        [$l8, $e8] = $obtenerEtags();
        $this->assertNotSame($e7, $e8);
        $this->assertNotSame($l7, $l8);
    }
}
