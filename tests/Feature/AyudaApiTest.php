<?php

namespace Tests\Feature;

use App\Models\AyudaArticulo;
use App\Models\AyudaValoracion;
use App\Models\Estudiante;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AyudaApiTest extends TestCase
{
    use RefreshDatabase;

    private function crearTokenEstudiante(string $correo = 'est.ayuda@ugb.edu.sv'): array
    {
        Estudiante::create([
            'codigo_estudiante' => 'SMIS009001',
            'nombres' => 'Lucia',
            'apellidos' => 'Ayuda',
            'correo_principal' => $correo,
            'correo_secundario' => $correo,
            'es_estudiante_activo' => true,
        ]);

        $user = User::create([
            'nombres' => 'Lucia',
            'apellidos' => 'Ayuda',
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        return [
            'user' => $user,
            'headers' => ['Authorization' => 'Bearer '.JwtService::generarToken($user)],
        ];
    }

    private function crearTokenAdministrativo(string $rol, string $correo): array
    {
        $user = User::create([
            'nombres' => ucfirst($rol),
            'apellidos' => 'Ayuda',
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => $rol,
            'estado' => 'activo',
        ]);

        PersonalAdministrativo::create([
            'user_id' => $user->id,
            'nombres' => ucfirst($rol),
            'apellidos' => 'Ayuda',
            'correo_institucional' => $correo,
            'rol' => $rol,
            'cargo' => $rol,
            'estado' => 'activo',
        ]);

        return [
            'user' => $user,
            'headers' => ['Authorization' => 'Bearer '.JwtService::generarToken($user)],
        ];
    }

    public function test_cada_rol_ve_solo_los_articulos_que_le_corresponden(): void
    {
        $estudiante = $this->crearTokenEstudiante();
        $supervisor = $this->crearTokenAdministrativo('supervisor', 'sup.ayuda@ugb.edu.sv');
        $vicedecano = $this->crearTokenAdministrativo('vice_decano', 'vice.ayuda@ugb.edu.sv');

        // Estudiante ve estudiante + todos
        $resEst = $this->withHeaders($estudiante['headers'])->getJson('/api/ayuda')
            ->assertStatus(200);
        $this->assertStringContainsString('no-store', (string) $resEst->headers->get('Cache-Control'));
        $rolesEst = collect($resEst->json('data'))->pluck('rol')->unique()->values()->all();
        $this->assertEqualsCanonicalizing(['estudiante', 'todos'], $rolesEst);

        // Supervisor ve supervisor + todos (nunca vice_decano ni estudiante)
        $resSup = $this->withHeaders($supervisor['headers'])->getJson('/api/ayuda')->assertStatus(200);
        $rolesSup = collect($resSup->json('data'))->pluck('rol')->unique()->values()->all();
        $this->assertEqualsCanonicalizing(['supervisor', 'todos'], $rolesSup);

        // Vicedecano ve vice_decano + supervisor + todos
        $resVice = $this->withHeaders($vicedecano['headers'])->getJson('/api/ayuda')->assertStatus(200);
        $rolesVice = collect($resVice->json('data'))->pluck('rol')->unique()->values()->all();
        $this->assertEqualsCanonicalizing(['vice_decano', 'supervisor', 'todos'], $rolesVice);
    }

    public function test_busqueda_sql_filtro_seccion_y_tope_50_resultados(): void
    {
        $supervisor = $this->crearTokenAdministrativo('supervisor', 'sup.search@ugb.edu.sv');

        // Búsqueda sobre término específico
        $resSearch = $this->withHeaders($supervisor['headers'])
            ->getJson('/api/ayuda?search='.urlencode('Expediente'))
            ->assertStatus(200);
        $titulos = collect($resSearch->json('data'))->pluck('titulo');
        $this->assertTrue($titulos->contains(fn ($t) => str_contains(strtolower((string) $t), 'expediente')));

        // Filtro por sección específica
        $resSeccion = $this->withHeaders($supervisor['headers'])
            ->getJson('/api/ayuda?seccion=panel')
            ->assertStatus(200);
        $secciones = collect($resSeccion->json('data'))->pluck('seccion')->unique()->values()->all();
        $this->assertSame(['panel'], $secciones);

        // Inserta 55 artículos extra para comprobar tope máximo 50
        for ($i = 1; $i <= 55; $i++) {
            AyudaArticulo::create([
                'rol' => 'supervisor',
                'seccion' => 'panel',
                'titulo' => "Artículo extra {$i}",
                'contenido' => 'Contenido adicional de prueba.',
                'orden' => 100 + $i,
                'activo' => true,
            ]);
        }

        $resTope = $this->withHeaders($supervisor['headers'])
            ->getJson('/api/ayuda?seccion=panel')
            ->assertStatus(200);
        $this->assertCount(50, $resTope->json('data'));
    }

    public function test_valoracion_se_guarda_una_vez_y_se_actualiza_sin_duplicar(): void
    {
        $estudiante = $this->crearTokenEstudiante('est.voto@ugb.edu.sv');
        $articulo = AyudaArticulo::where('rol', 'estudiante')->where('activo', true)->firstOrFail();

        $this->withHeaders($estudiante['headers'])
            ->postJson("/api/ayuda/{$articulo->id}/valoracion", ['util' => true])
            ->assertStatus(200)
            ->assertJsonPath('data.articulo_id', $articulo->id)
            ->assertJsonPath('data.util', true);

        $this->withHeaders($estudiante['headers'])
            ->postJson("/api/ayuda/{$articulo->id}/valoracion", ['util' => false])
            ->assertStatus(200)
            ->assertJsonPath('data.util', false);

        $this->assertSame(1, AyudaValoracion::where('articulo_id', $articulo->id)->where('user_id', $estudiante['user']->id)->count());
        $this->assertDatabaseHas('ayuda_valoraciones', [
            'articulo_id' => $articulo->id,
            'user_id' => $estudiante['user']->id,
            'util' => false,
        ]);

        // Al volver a consultar /api/ayuda refleja mi_valoracion = false
        $resLista = $this->withHeaders($estudiante['headers'])->getJson('/api/ayuda')->assertStatus(200);
        $encontrado = collect($resLista->json('data'))->firstWhere('id', $articulo->id);
        $this->assertFalse($encontrado['mi_valoracion']);
    }

    public function test_articulo_ajeno_o_inexistente_devuelve_404_y_sin_token_401(): void
    {
        $this->getJson('/api/ayuda')->assertStatus(401);

        $estudiante = $this->crearTokenEstudiante('est.ajeno@ugb.edu.sv');
        $articuloVicedecano = AyudaArticulo::where('rol', 'vice_decano')->firstOrFail();

        // Un estudiante intentando valorar un artículo de vicedecano recibe 404
        $this->withHeaders($estudiante['headers'])
            ->postJson("/api/ayuda/{$articuloVicedecano->id}/valoracion", ['util' => true])
            ->assertStatus(404);

        // Artículo inactivo o inexistente devuelve 404
        $this->withHeaders($estudiante['headers'])
            ->postJson('/api/ayuda/999999/valoracion', ['util' => true])
            ->assertStatus(404);
    }

    public function test_rol_desconocido_es_rechazado_con_403(): void
    {
        $user = User::create([
            'nombres' => 'Rol',
            'apellidos' => 'Desconocido',
            'correo_institucional' => 'desconocido@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'admin',
            'estado' => 'activo',
        ]);

        $headers = ['Authorization' => 'Bearer '.JwtService::generarToken($user)];

        $this->withHeaders($headers)->getJson('/api/ayuda')->assertStatus(403);
    }

    public function test_rutas_ayuda_aplican_rate_limit(): void
    {
        $supervisor = $this->crearTokenAdministrativo('supervisor', 'sup.rate@ugb.edu.sv');
        $articulo = AyudaArticulo::where('rol', 'supervisor')->where('activo', true)->firstOrFail();

        for ($i = 0; $i < 30; $i++) {
            $this->withHeaders($supervisor['headers'])
                ->postJson("/api/ayuda/{$articulo->id}/valoracion", ['util' => true])
                ->assertStatus(200);
        }

        $this->withHeaders($supervisor['headers'])
            ->postJson("/api/ayuda/{$articulo->id}/valoracion", ['util' => true])
            ->assertStatus(429);
    }

    public function test_ruta_publica_devuelve_solo_articulos_publicos_sin_token_y_privados_con_token(): void
    {
        $resPublica = $this->getJson('/api/ayuda/publica')
            ->assertStatus(200);
        $this->assertStringContainsString('no-store', (string) $resPublica->headers->get('Cache-Control'));

        $titulosPublicos = collect($resPublica->json('data'))->pluck('titulo')->values()->all();
        $this->assertEqualsCanonicalizing([
            'Cómo iniciar sesión con tu correo institucional',
            'Cómo recuperar tu contraseña en 90 segundos',
        ], $titulosPublicos);

        // Con token de estudiante siguen viéndose todos los artículos del rol + todos
        $estudiante = $this->crearTokenEstudiante('est.publica@ugb.edu.sv');
        $resPrivada = $this->withHeaders($estudiante['headers'])
            ->getJson('/api/ayuda')
            ->assertStatus(200);
        $this->assertGreaterThan(count($titulosPublicos), count($resPrivada->json('data')));
    }
}
