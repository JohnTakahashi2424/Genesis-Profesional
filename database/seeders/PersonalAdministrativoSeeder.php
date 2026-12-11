<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class PersonalAdministrativoSeeder extends Seeder
{
    /**
     * Registra datos ficticios en el padrón personal_administrativo (sin crear usuarios
     * previos en users) para probar el flujo completo de registro y login desde la app.
     * Prohibido en producción.
     */
    public function run(): void
    {
        if (app()->isProduction()) {
            throw new \RuntimeException('La ejecución de seeders está deshabilitada en producción.');
        }

        $ahora = now();

        $padronPersonal = [
            [
                'nombres' => 'Supervisor Demo',
                'apellidos' => 'Pasantias',
                'correo_institucional' => 'supervisor.demo@ugb.edu.sv',
                'rol' => 'supervisor',
                'estado' => 'activo',
                'telefono' => '0000-2001',
                'direccion' => 'Campus Prueba San Miguel, Edificio Demo',
            ],
            [
                'nombres' => 'Vicedecano Demo',
                'apellidos' => 'Facultad',
                'correo_institucional' => 'vicedecano.demo@ugb.edu.sv',
                'rol' => 'vice_decano',
                'estado' => 'activo',
                'telefono' => '0000-2002',
                'direccion' => 'Campus Prueba San Miguel, Decanato Demo',
            ],
            [
                'nombres' => 'Supervisor Inactivo',
                'apellidos' => 'Prueba',
                'correo_institucional' => 'supervisor.inactivo@ugb.edu.sv',
                'rol' => 'supervisor',
                'estado' => 'inactivo',
                'telefono' => '0000-2003',
                'direccion' => 'Dirección ficticia #3, Ciudad Demo',
            ],
            [
                'nombres' => 'Nuevo Supervisor',
                'apellidos' => 'Registro Demo',
                'correo_institucional' => 'nuevo.supervisor@ugb.edu.sv',
                'rol' => 'supervisor',
                'estado' => 'activo',
                'telefono' => '0000-2004',
                'direccion' => 'Dirección ficticia #4, Ciudad Demo',
            ],
            [
                'nombres' => 'Nuevo Vicedecano',
                'apellidos' => 'Registro Demo',
                'correo_institucional' => 'nuevo.vicedecano@ugb.edu.sv',
                'rol' => 'vice_decano',
                'estado' => 'activo',
                'telefono' => '0000-2005',
                'direccion' => 'Dirección ficticia #5, Ciudad Demo',
            ],
            [
                'nombres' => 'Administrativo Inactivo',
                'apellidos' => 'Registro Demo',
                'correo_institucional' => 'inactivo.registro@ugb.edu.sv',
                'rol' => 'supervisor',
                'estado' => 'inactivo',
                'telefono' => '0000-2006',
                'direccion' => 'Dirección ficticia #6, Ciudad Demo',
            ],
        ];

        foreach ($padronPersonal as $persona) {
            DB::table('personal_administrativo')->updateOrInsert(
                ['correo_institucional' => $persona['correo_institucional']],
                [
                    'user_id' => null,
                    'nombres' => $persona['nombres'],
                    'apellidos' => $persona['apellidos'],
                    'password' => null,
                    'cargo' => $persona['rol'],
                    'rol' => $persona['rol'],
                    'estado' => $persona['estado'],
                    'telefono' => $persona['telefono'],
                    'direccion' => $persona['direccion'],
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]
            );
        }

        // Asegurar que los correos demo queden libres en users para poder probar el registro en la UI
        DB::table('users')
            ->whereIn('correo_institucional', array_column($padronPersonal, 'correo_institucional'))
            ->delete();

        // Marcar como verificadas únicamente las cuentas sintéticas de prueba existentes en entorno no productivo
        DB::table('users')
            ->where('correo_institucional', 'like', 'test%@ugb.edu.sv')
            ->whereNull('email_verificado_at')
            ->update(['email_verificado_at' => $ahora]);
    }
}
