<?php

namespace Tests\Feature;

use App\Models\AuditoriaUsuario;
use App\Models\Estudiante;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class GestionUsuariosApiTest extends TestCase
{
    use RefreshDatabase;

    private function crearAdministrativo(string $rol, string $correo, string $estado = 'activo'): array
    {
        $user = User::create([
            'nombres' => ucfirst($rol),
            'apellidos' => 'Demo',
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => $rol,
            'estado' => $estado,
        ]);

        $personal = PersonalAdministrativo::create([
            'user_id' => $user->id,
            'nombres' => ucfirst($rol),
            'apellidos' => 'Demo',
            'correo_institucional' => $correo,
            'rol' => $rol,
            'cargo' => $rol,
            'estado' => $estado,
        ]);

        return [
            'user' => $user,
            'personal' => $personal,
            'headers' => ['Authorization' => 'Bearer '.JwtService::generarToken($user)],
        ];
    }

    private function crearEstudianteUsuario(string $correo = 'est.gestion@ugb.edu.sv', bool $enPadron = true): array
    {
        if ($enPadron) {
            Estudiante::create([
                'codigo_estudiante' => 'SMIS009200',
                'nombres' => 'Diego',
                'apellidos' => 'Estudiante',
                'correo_principal' => $correo,
                'correo_secundario' => $correo,
                'es_estudiante_activo' => true,
            ]);
        }

        $user = User::create([
            'nombres' => 'Diego',
            'apellidos' => 'Estudiante',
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

    public function test_solo_vicedecano_puede_usar_gestion_supervisor_estudiante_e_inactivo_reciben_403(): void
    {
        $vice = $this->crearAdministrativo('vice_decano', 'vice.gestion@ugb.edu.sv');
        $sup = $this->crearAdministrativo('supervisor', 'sup.gestion@ugb.edu.sv');
        $est = $this->crearEstudianteUsuario();

        $inactivo = User::create([
            'nombres' => 'Vice',
            'apellidos' => 'Inactivo',
            'correo_institucional' => 'vice.inactivo@ugb.edu.sv',
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => 'vice_decano',
            'estado' => 'inactivo',
        ]);
        PersonalAdministrativo::create([
            'user_id' => $inactivo->id,
            'nombres' => 'Vice',
            'apellidos' => 'Inactivo',
            'correo_institucional' => 'vice.inactivo@ugb.edu.sv',
            'rol' => 'vice_decano',
            'cargo' => 'vice_decano',
            'estado' => 'inactivo',
        ]);
        $headersInactivo = ['Authorization' => 'Bearer '.JwtService::generarToken($inactivo)];

        // Sin token -> 401
        $this->getJson('/api/gestion/usuarios')->assertStatus(401);

        foreach ([$sup['headers'], $est['headers'], $headersInactivo] as $hdrs) {
            $this->withHeaders($hdrs)->getJson('/api/gestion/usuarios')->assertStatus(403);
            $this->withHeaders($hdrs)->patchJson("/api/gestion/usuarios/{$est['user']->id}/estado", [
                'estado' => 'inactivo',
                'motivo' => 'Intento sin permiso',
            ])->assertStatus(403);
            $this->withHeaders($hdrs)->getJson('/api/gestion/personal')->assertStatus(403);
            $this->withHeaders($hdrs)->postJson('/api/gestion/personal', [
                'nombres' => 'Nuevo',
                'apellidos' => 'Sup',
                'correo' => 'nuevo.sup@ugb.edu.sv',
                'rol' => 'supervisor',
            ])->assertStatus(403);
            $this->withHeaders($hdrs)->patchJson("/api/gestion/personal/{$sup['personal']->id}", [
                'nombres' => 'Editado',
            ])->assertStatus(403);
        }

        // Vicedecano sí consulta y sin datos sensibles
        $res = $this->withHeaders($vice['headers'])->getJson('/api/gestion/usuarios')->assertStatus(200);
        $this->assertStringContainsString('no-store', (string) $res->headers->get('Cache-Control'));
        $primerItem = $res->json('data.0');
        $this->assertArrayNotHasKey('password', $primerItem);
        $this->assertArrayHasKey('en_padron', $primerItem);
    }

    public function test_nadie_se_desactiva_a_si_mismo_ni_deja_al_sistema_sin_vicedecano_activo(): void
    {
        $vice1 = $this->crearAdministrativo('vice_decano', 'vice1.unico@ugb.edu.sv');
        $vice2 = $this->crearAdministrativo('vice_decano', 'vice2.unico@ugb.edu.sv');

        // Auto-desactivación -> 422
        $this->withHeaders($vice1['headers'])
            ->patchJson("/api/gestion/usuarios/{$vice1['user']->id}/estado", [
                'estado' => 'inactivo',
                'motivo' => 'Auto bloqueo',
            ])
            ->assertStatus(422);

        // Vice1 desactiva a Vice2 -> OK (queda Vice1 activo)
        $this->withHeaders($vice1['headers'])
            ->patchJson("/api/gestion/usuarios/{$vice2['user']->id}/estado", [
                'estado' => 'inactivo',
                'motivo' => 'Fin de período',
            ])
            ->assertStatus(200);

        // Vice2 queda inactivo incluso vía su personal: intentar degradar/desactivar al último vicedecano (Vice1 por otro actor hipotético, o Vice1 por sí mismo / otro vicedecano)
        // Probamos que otro actor vicedecano tampoco puede dejar 0 vicedecanos activos por /personal
        $this->withHeaders($vice1['headers'])
            ->patchJson("/api/gestion/personal/{$vice1['personal']->id}", [
                'rol' => 'supervisor',
            ])
            ->assertStatus(422);

        // Reactivamos a Vice2 y ahora Vice2 intenta dejar a Vice1 como supervisor y luego inactivar a sí mismo -> solo bloquea el último
        $this->withHeaders($vice1['headers'])
            ->patchJson("/api/gestion/usuarios/{$vice2['user']->id}/estado", [
                'estado' => 'activo',
                'motivo' => 'Reingreso',
            ])
            ->assertStatus(200);

        $this->withHeaders($vice2['headers'])
            ->patchJson("/api/gestion/personal/{$vice1['personal']->id}", [
                'rol' => 'supervisor',
            ])
            ->assertStatus(200);

        // Ahora Vice2 es el único vicedecano activo; ni siquiera por otro endpoint debe quedarse el sistema en 0
        // (Además Vice2 no puede desactivarse a sí mismo ni degradarse)
        $this->withHeaders($vice2['headers'])
            ->patchJson("/api/gestion/personal/{$vice2['personal']->id}", [
                'estado' => 'inactivo',
            ])
            ->assertStatus(422);
    }

    public function test_desactivar_corta_sesion_al_instante_sincroniza_personal_y_registra_auditoria(): void
    {
        $vice = $this->crearAdministrativo('vice_decano', 'vice.corte@ugb.edu.sv');
        $sup = $this->crearAdministrativo('supervisor', 'sup.corte@ugb.edu.sv');

        // Antes de desactivar, el supervisor accede sin problemas
        $this->withHeaders($sup['headers'])->getJson('/api/supervision/resumen')->assertStatus(200);

        // Desactivar sin motivo falla 422
        $this->withHeaders($vice['headers'])
            ->patchJson("/api/gestion/usuarios/{$sup['user']->id}/estado", [
                'estado' => 'inactivo',
                'motivo' => '   ',
            ])
            ->assertStatus(422);

        // Desactivar con motivo válido -> 200
        $this->withHeaders($vice['headers'])
            ->patchJson("/api/gestion/usuarios/{$sup['user']->id}/estado", [
                'estado' => 'inactivo',
                'motivo' => 'Baja temporal del ciclo',
            ])
            ->assertStatus(200);

        // En la siguiente petición el supervisor recibe 403 CUENTA_INACTIVA
        $this->withHeaders($sup['headers'])
            ->getJson('/api/supervision/resumen')
            ->assertStatus(403)
            ->assertJsonPath('codigo', 'CUENTA_INACTIVA');

        // Se actualizó también personal_administrativo.estado
        $this->assertSame('inactivo', $sup['personal']->fresh()->estado);

        // Quedó registrado en auditoria_usuarios
        $audit = AuditoriaUsuario::where('objetivo_user_id', $sup['user']->id)
            ->where('accion', 'cambiar_estado_usuario')
            ->first();
        $this->assertNotNull($audit);
        $this->assertSame($vice['user']->id, $audit->actor_user_id);
        $this->assertSame('activo', $audit->valor_anterior['estado']);
        $this->assertSame('inactivo', $audit->valor_nuevo['estado']);
        $this->assertSame('Baja temporal del ciclo', $audit->motivo);
    }

    public function test_personal_rechaza_otro_dominio_duplicado_o_estudiante_y_audita_alta_y_edicion(): void
    {
        $vice = $this->crearAdministrativo('vice_decano', 'vice.personal@ugb.edu.sv');
        $this->crearEstudianteUsuario('alumno.unico@ugb.edu.sv', true);

        // Dominio externo -> 422
        $this->withHeaders($vice['headers'])->postJson('/api/gestion/personal', [
            'nombres' => 'Ext',
            'apellidos' => 'User',
            'correo' => 'ext@gmail.com',
            'rol' => 'supervisor',
        ])->assertStatus(422);

        // Correo que pertenece a estudiantes -> 422
        $this->withHeaders($vice['headers'])->postJson('/api/gestion/personal', [
            'nombres' => 'Alumno',
            'apellidos' => 'Padron',
            'correo' => 'alumno.unico@ugb.edu.sv',
            'rol' => 'supervisor',
        ])->assertStatus(422);

        // Alta válida -> 201 + auditoría
        $resAlta = $this->withHeaders($vice['headers'])->postJson('/api/gestion/personal', [
            'nombres' => 'Elena',
            'apellidos' => 'Ramírez',
            'correo' => 'elena.ramirez@ugb.edu.sv',
            'rol' => 'supervisor',
            'facultad' => 'Ciencia y Tecnología',
            'titulo' => 'Ing.',
        ])->assertStatus(201);

        $personalId = (int) $resAlta->json('data.id');

        $this->assertDatabaseHas('auditoria_usuarios', [
            'actor_user_id' => $vice['user']->id,
            'objetivo_personal_id' => $personalId,
            'accion' => 'crear_personal',
        ]);

        // Correo duplicado -> 422
        $this->withHeaders($vice['headers'])->postJson('/api/gestion/personal', [
            'nombres' => 'Otra',
            'apellidos' => 'Persona',
            'correo' => 'elena.ramirez@ugb.edu.sv',
            'rol' => 'supervisor',
        ])->assertStatus(422);

        // Edición -> 200 + auditoría
        $this->withHeaders($vice['headers'])->patchJson("/api/gestion/personal/{$personalId}", [
            'titulo' => 'MSc.',
            'facultad' => 'Ingeniería',
        ])->assertStatus(200);

        $this->assertDatabaseHas('auditoria_usuarios', [
            'actor_user_id' => $vice['user']->id,
            'objetivo_personal_id' => $personalId,
            'accion' => 'actualizar_personal',
        ]);
    }
}
