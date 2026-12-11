<?php

namespace Tests\Feature;

use App\Models\Estudiante;
use App\Models\InformeFinal;
use App\Models\Pasante;
use App\Models\Reporte;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PasanteFasesTest extends TestCase
{
    use RefreshDatabase;

    public function test_calcula_las_4_fases_y_estado_finalizado_con_etiquetas_de_supervision(): void
    {
        $correo = 'est.fases@ugb.edu.sv';

        $estudiante = Estudiante::create([
            'codigo_estudiante' => 'SMIS009100',
            'nombres' => 'Marta',
            'apellidos' => 'Fases',
            'correo_principal' => $correo,
            'correo_secundario' => $correo,
            'es_estudiante_activo' => true,
        ]);

        $user = User::create([
            'nombres' => 'Marta',
            'apellidos' => 'Fases',
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        $headers = ['Authorization' => 'Bearer '.JwtService::generarToken($user)];

        $pasante = Pasante::create([
            'user_id' => $user->id,
            'estudiante_id' => $estudiante->id,
            'area' => 'Sistemas',
            'tipo_pasantia' => 'interna',
            'estado' => 'en_proceso',
        ]);

        // 1. Fase 1: Inicio (sin reportes ni informe)
        $res1 = $this->withHeaders($headers)->getJson('/api/pasante/estado')->assertStatus(200);
        $res1->assertJsonPath('pasantia.fase_actual', 'Fase 1: Inicio');
        $res1->assertJsonPath('pasantia.fases.fase_1.nombre', 'Fase 1: Inicio');
        $res1->assertJsonPath('pasantia.fases.fase_1.estado', 'en_proceso');
        $res1->assertJsonPath('pasantia.fases.fase_2.estado', 'pendiente');
        $res1->assertJsonPath('pasantia.fases.fase_3.estado', 'pendiente');
        $res1->assertJsonPath('pasantia.fases.fase_4.estado', 'pendiente');

        // 2. Fase 2: Proceso (reporte enviado, no borrador)
        Reporte::create([
            'pasante_id' => $pasante->id,
            'user_id' => $user->id,
            'area_pasantia' => 'Sistemas',
            'nombre_pasante' => 'Marta Fases',
            'mes' => 'Marzo',
            'fecha_inicio' => '2026-03-01',
            'fecha_fin' => '2026-03-31',
            'objetivo' => 'Avance',
            'estado' => 'Enviado',
            'evidencias' => [],
        ]);

        $res2 = $this->withHeaders($headers)->getJson('/api/pasante/estado')->assertStatus(200);
        $res2->assertJsonPath('pasantia.fase_actual', 'Fase 2: Proceso');
        $res2->assertJsonPath('pasantia.fases.fase_1.estado', 'completado');
        $res2->assertJsonPath('pasantia.fases.fase_2.nombre', 'Fase 2: Proceso');
        $res2->assertJsonPath('pasantia.fases.fase_2.estado', 'en_proceso');
        $res2->assertJsonPath('pasantia.fases.fase_3.estado', 'pendiente');
        $res2->assertJsonPath('pasantia.fases.fase_4.estado', 'pendiente');

        // 3. Fase 3: Informe final (informe enviado en revisión)
        InformeFinal::create([
            'pasante_id' => $pasante->id,
            'user_id' => $user->id,
            'nombre_pasante' => 'Marta Fases',
            'institucion' => 'UGB',
            'presentacion' => 'P',
            'generalidades' => 'G',
            'procedimiento_pasantia' => 'PP',
            'descripcion_empresa' => 'DE',
            'descripcion_pasantia' => 'DP',
            'estado' => 'En revisión',
        ]);

        $res3 = $this->withHeaders($headers)->getJson('/api/pasante/estado')->assertStatus(200);
        $res3->assertJsonPath('pasantia.fase_actual', 'Fase 3: Informe final');
        $res3->assertJsonPath('pasantia.fases.fase_1.estado', 'completado');
        $res3->assertJsonPath('pasantia.fases.fase_2.estado', 'completado');
        $res3->assertJsonPath('pasantia.fases.fase_3.nombre', 'Fase 3: Informe final');
        $res3->assertJsonPath('pasantia.fases.fase_3.estado', 'en_proceso');
        $res3->assertJsonPath('pasantia.fases.fase_4.estado', 'pendiente');

        // 4. Fase 4: Finalizado (pasantes.estado = 'completada' -> las 4 quedan en completado)
        $pasante->update(['estado' => 'completada']);

        $res4 = $this->withHeaders($headers)->getJson('/api/pasante/estado')->assertStatus(200);
        $res4->assertJsonPath('pasantia.fase_actual', 'Fase 4: Finalizado');
        $res4->assertJsonPath('pasantia.finalizado', true);
        $res4->assertJsonPath('pasantia.fases.fase_1.estado', 'completado');
        $res4->assertJsonPath('pasantia.fases.fase_2.estado', 'completado');
        $res4->assertJsonPath('pasantia.fases.fase_3.estado', 'completado');
        $res4->assertJsonPath('pasantia.fases.fase_4.nombre', 'Fase 4: Finalizado');
        $res4->assertJsonPath('pasantia.fases.fase_4.estado', 'completado');
    }
}
