<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('La ejecución de seeders está deshabilitada en producción.');
        }

        // Estudiantes ficticios de prueba (datos sintéticos para entorno local/pruebas)
        $estudiantes = [];
        for ($i = 1; $i <= 8; $i++) {
            $codigo = sprintf('TEST%06d', $i);
            $correoInst = strtolower($codigo) . '@ugb.edu.sv';
            $estudiantes[] = [
                'codigo_estudiante' => $codigo,
                'nombres' => sprintf('Estudiante Demo %02d', $i),
                'apellidos' => sprintf('Apellido Prueba %02d', $i),
                'genero' => ($i % 2 === 0) ? 'Femenino' : 'Masculino',
                'estado_civil' => 'Soltero',
                'dui' => sprintf('0000%04d-0', $i),
                'direccion' => sprintf('Dirección ficticia #%d, Ciudad Demo', $i),
                'fecha_nacimiento' => sprintf('2000-01-%02d', $i),
                'departamento_nacimiento' => 'SAN SALVADOR',
                'municipio_nacimiento' => 'SAN SALVADOR',
                'pais' => 'EL SALVADOR',
                'correo_principal' => sprintf('estudiante%d@example.com', $i),
                'correo_secundario' => $correoInst,
                'telefono' => sprintf('0000-%04d', $i),
                'celular' => sprintf('0000-%04d', 1000 + $i),
                'es_estudiante_activo' => true,
                'carrera' => 'Ingeniería en Sistemas y Redes Informáticas',
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        DB::table('estudiantes')->insert($estudiantes);

        // Contraseña segura parametrizada o generada en memoria (CWE-259)
        $claveSeeder = env('SEEDER_DEFAULT_PASSWORD') ?: \Illuminate\Support\Str::random(24);
        $passwordHashGenerado = Hash::make($claveSeeder);

        // 2. Personal Administrativo de prueba (Supervisores y Vicedecano)
        $supervisorId = DB::table('personal_administrativo')->insertGetId([
            'nombres' => 'Supervisor Demo',
            'apellidos' => 'Prueba',
            'correo_institucional' => 'supervisor@ugb.edu.sv',
            'password' => $passwordHashGenerado,
            'cargo' => 'supervisor',
        ]);

        DB::table('personal_administrativo')->insert([
            'nombres' => 'Vicedecano Demo',
            'apellidos' => 'Prueba',
            'correo_institucional' => 'vicedecano@ugb.edu.sv',
            'password' => $passwordHashGenerado,
            'cargo' => 'vice_decano',
        ]);

        // 3. Usuarios de sistema de prueba (login)
        $pasante1Id = DB::table('usuarios')->insertGetId([
            'nombres' => 'Estudiante Demo 02',
            'apellidos' => 'Apellido Prueba 02',
            'correo_institucional' => 'test000002@ugb.edu.sv',
            'password' => $passwordHashGenerado,
            'rol' => 'pasante',
            'estado' => 'activo',
        ]);

        $pasante2Id = DB::table('usuarios')->insertGetId([
            'nombres' => 'Estudiante Demo 03',
            'apellidos' => 'Apellido Prueba 03',
            'correo_institucional' => 'test000003@ugb.edu.sv',
            'password' => $passwordHashGenerado,
            'rol' => 'pasante',
            'estado' => 'activo',
        ]);

        DB::table('usuarios')->insertGetId([
            'nombres' => 'Supervisor Demo',
            'apellidos' => 'Prueba',
            'correo_institucional' => 'supervisor@ugb.edu.sv',
            'password' => $passwordHashGenerado,
            'rol' => 'supervisor',
            'estado' => 'activo',
        ]);

        DB::table('usuarios')->insertGetId([
            'nombres' => 'Vicedecano Demo',
            'apellidos' => 'Prueba',
            'correo_institucional' => 'vicedecano@ugb.edu.sv',
            'password' => $passwordHashGenerado,
            'rol' => 'vice_decano',
            'estado' => 'activo',
        ]);

        // 4. Perfiles de Pasantes
        DB::table('pasantes')->insert([
            'user_id' => $pasante1Id,
            'area' => 'Ingeniería en Sistemas',
            'tipo_pasantia' => 'interna',
            'estado' => 'en_proceso',
            'fase_actual' => 'Fase 2',
            'fase1_curriculum' => 'completado',
            'fase2_aceptado' => 'completado',
            'fase3_practicas' => 'pendiente',
            'fase4_informe_final' => 'pendiente',
            'supervisor_id' => $supervisorId,
            'horas_aprobadas' => 0.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('pasantes')->insert([
            'user_id' => $pasante2Id,
            'area' => 'Ingeniería en Sistemas',
            'tipo_pasantia' => 'externa',
            'estado' => 'en_proceso',
            'fase_actual' => 'Fase 2',
            'fase1_curriculum' => 'completado',
            'fase2_aceptado' => 'completado',
            'fase3_practicas' => 'pendiente',
            'fase4_informe_final' => 'pendiente',
            'supervisor_id' => $supervisorId,
            'horas_aprobadas' => 0.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // 5. Vacantes
        DB::table('vacantes')->insert([
            ['empresa' => 'TechCorp', 'area' => 'desarrollo', 'descripcion' => 'Desarrollador Frontend Jr. - React/Vue', 'estado' => 'activa'],
            ['empresa' => 'DesignStudio', 'area' => 'diseño', 'descripcion' => 'Diseñador UI/UX para aplicaciones móviles', 'estado' => 'activa'],
            ['empresa' => 'CloudNet', 'area' => 'infraestructura', 'descripcion' => 'Administrador de servidores Linux', 'estado' => 'activa'],
            ['empresa' => 'SecureTech', 'area' => 'seguridad', 'descripcion' => 'Analista de seguridad informática Jr.', 'estado' => 'activa'],
            ['empresa' => 'DataFlow', 'area' => 'desarrollo', 'descripcion' => 'Desarrollador Backend - Node.js/Python', 'estado' => 'activa'],
        ]);
    }
}