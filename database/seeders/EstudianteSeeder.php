<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class EstudianteSeeder extends Seeder
{
    /**
     * Run the database seeds.
     * Contiene únicamente registros ficticios de prueba para entornos locales.
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('La ejecución de seeders está deshabilitada en producción.');
        }

        $estudiantes = [];

        // 28 estudiantes ficticios activos (equivalente de pruebas locales)
        for ($i = 1; $i <= 28; $i++) {
            $codigo = sprintf('TEST%06d', 100 + $i);
            $estudiantes[] = [
                'codigo_estudiante' => $codigo,
                'nombres' => sprintf('Estudiante Prueba %02d', $i),
                'apellidos' => sprintf('Apellido Demo %02d', $i),
                'genero' => ($i % 2 === 0) ? 'Femenino' : 'Masculino',
                'estado_civil' => 'Soltero',
                'dui' => sprintf('0000%04d-0', 100 + $i),
                'direccion' => sprintf('Dirección ficticia #%d, Ciudad Demo', 100 + $i),
                'fecha_nacimiento' => sprintf('2000-01-%02d', (($i - 1) % 28) + 1),
                'departamento_nacimiento' => 'SAN SALVADOR',
                'municipio_nacimiento' => 'SAN SALVADOR',
                'pais' => 'EL SALVADOR',
                'correo_principal' => sprintf('estudiante%d@example.com', 100 + $i),
                'correo_secundario' => strtolower($codigo) . '@ugb.edu.sv',
                'telefono' => sprintf('0000-%04d', 100 + $i),
                'celular' => sprintf('0000-%04d', 1100 + $i),
                'es_estudiante_activo' => true,
                'carrera' => 'Ingeniería en Sistemas y Redes Informáticas',
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        // 5 estudiantes ficticios inactivos (pruebas de rechazo en registro)
        for ($i = 1; $i <= 5; $i++) {
            $codigo = sprintf('TEST%06d', 900 + $i);
            $estudiantes[] = [
                'codigo_estudiante' => $codigo,
                'nombres' => sprintf('Estudiante Inactivo %02d', $i),
                'apellidos' => sprintf('Apellido Demo %02d', 900 + $i),
                'genero' => ($i % 2 === 0) ? 'Femenino' : 'Masculino',
                'estado_civil' => 'Soltero',
                'dui' => sprintf('0000%04d-0', 900 + $i),
                'direccion' => sprintf('Dirección ficticia #%d, Ciudad Demo', 900 + $i),
                'fecha_nacimiento' => sprintf('2000-02-%02d', $i),
                'departamento_nacimiento' => 'SAN MIGUEL',
                'municipio_nacimiento' => 'SAN MIGUEL',
                'pais' => 'EL SALVADOR',
                'correo_principal' => sprintf('estudiante%d@example.com', 900 + $i),
                'correo_secundario' => strtolower($codigo) . '@ugb.edu.sv',
                'telefono' => sprintf('0000-%04d', 900 + $i),
                'celular' => sprintf('0000-%04d', 1900 + $i),
                'es_estudiante_activo' => false,
                'carrera' => 'Ingeniería en Sistemas y Redes Informáticas',
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        DB::table('estudiantes')->upsert(
            $estudiantes,
            ['codigo_estudiante'],
            [
                'nombres',
                'apellidos',
                'genero',
                'estado_civil',
                'dui',
                'direccion',
                'fecha_nacimiento',
                'departamento_nacimiento',
                'municipio_nacimiento',
                'pais',
                'correo_principal',
                'correo_secundario',
                'telefono',
                'celular',
                'es_estudiante_activo',
                'carrera',
                'updated_at',
            ]
        );
    }
}