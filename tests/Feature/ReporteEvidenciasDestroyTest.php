<?php

namespace Tests\Feature;

use App\Models\Estudiante;
use App\Models\Reporte;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ReporteEvidenciasDestroyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        $this->artisan('migrate');
    }

    public function test_destroy_elimina_archivos_de_evidencias_en_storage_y_respeta_otras_rutas(): void
    {
        $correo = 'carlos.ruiz' . bin2hex(random_bytes(4)) . '@ugb.edu.sv';
        Estudiante::create([
            'codigo_estudiante' => explode('@', $correo)[0],
            'nombres' => 'Carlos',
            'apellidos' => 'Ruiz',
            'correo_principal' => $correo,
            'correo_secundario' => $correo,
            'es_estudiante_activo' => true,
        ]);

        $usuario = User::create([
            'nombres' => 'Carlos',
            'apellidos' => 'Ruiz',
            'correo_institucional' => $correo,
            'password' => bcrypt('Secret123*'),
            'rol' => 'estudiante',
            'estado' => 'activo',
        ]);

        Storage::disk('public')->put('reportes/evidencias/foto_1.png', 'contenido-evidencia-1');
        Storage::disk('public')->put('reportes/evidencias/foto_2.png', 'contenido-evidencia-2');
        Storage::disk('public')->put('otra_carpeta/no_tocar.png', 'contenido-ajeno');

        $reporte = Reporte::create([
            'user_id' => $usuario->id,
            'area_pasantia' => 'Sistemas',
            'nombre_pasante' => 'Carlos Ruiz',
            'mes' => 'Abril',
            'fecha_inicio' => '2026-04-01',
            'fecha_fin' => '2026-04-30',
            'objetivo' => 'Caracterizacion destroy evidencias',
            'estado' => 'Enviado',
            'evidencias' => [
                '/api/storage/reportes/evidencias/foto_1.png',
                '/api/storage/reportes/evidencias/foto_2.png',
                '/api/storage/otra_carpeta/no_tocar.png',
                'https://example.com/externa.png',
            ],
        ]);

        $headers = ['Authorization' => 'Bearer ' . JwtService::generarToken($usuario)];

        $response = $this->withHeaders($headers)
            ->deleteJson('/api/reportes/' . $reporte->id);

        $response->assertStatus(200)
            ->assertJson([
                'exito' => true,
                'mensaje' => 'Reporte eliminado correctamente.',
            ]);

        $this->assertNull(Reporte::find($reporte->id));
        Storage::disk('public')->assertMissing('reportes/evidencias/foto_1.png');
        Storage::disk('public')->assertMissing('reportes/evidencias/foto_2.png');
        Storage::disk('public')->assertExists('otra_carpeta/no_tocar.png');
    }
}
