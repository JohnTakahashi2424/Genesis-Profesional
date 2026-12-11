<?php

namespace Tests\Feature;

use App\Models\AsignacionSupervision;
use App\Models\CurriculumVitae;
use App\Models\Estudiante;
use App\Models\InformeFinal;
use App\Models\Pasante;
use App\Models\PersonalAdministrativo;
use App\Models\Portafolio;
use App\Models\Reporte;
use App\Models\User;
use App\Services\JwtService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class BloqueB1AccesoTest extends TestCase
{
    use RefreshDatabase;

    private User $alumnoDueno;

    private User $alumnoAjeno;

    private User $supervisorDueno;

    private User $supervisorAjeno;

    private User $vicedecano;

    private Pasante $pasanteDueno;

    private Reporte $reporteDueno;

    private InformeFinal $informeDueno;

    private array $hdrSupervisorDueno;

    private array $hdrSupervisorAjeno;

    private array $hdrVicedecano;

    private array $hdrAlumnoAjeno;

    protected function setUp(): void
    {
        parent::setUp();

        $this->alumnoDueno = $this->crearUsuario('alumno.dueno@ugb.edu.sv', 'estudiante', 'Alumno', 'Dueño');
        $this->alumnoAjeno = $this->crearUsuario('alumno.ajeno@ugb.edu.sv', 'estudiante', 'Alumno', 'Ajeno');
        $this->supervisorDueno = $this->crearUsuario('sup.dueno@ugb.edu.sv', 'supervisor', 'Sup', 'Dueño');
        $this->supervisorAjeno = $this->crearUsuario('sup.ajeno@ugb.edu.sv', 'supervisor', 'Sup', 'Ajeno');
        $this->vicedecano = $this->crearUsuario('vicedecano.b1@ugb.edu.sv', 'vice_decano', 'Vice', 'Decano');

        $est = Estudiante::create([
            'codigo_estudiante' => 'SMB10001',
            'nombres' => 'Alumno',
            'apellidos' => 'Dueño',
            'correo_secundario' => $this->alumnoDueno->correo_institucional,
            'es_estudiante_activo' => true,
            'carrera' => 'Sistemas',
        ]);

        $this->pasanteDueno = Pasante::create([
            'user_id' => $this->alumnoDueno->id,
            'estudiante_id' => $est->id,
            'supervisor_id' => $this->supervisorDueno->id,
            'area' => 'Sistemas',
            'tipo_pasantia' => 'interna',
            'estado' => 'en_proceso',
        ]);

        AsignacionSupervision::create([
            'pasante_id' => $this->pasanteDueno->id,
            'supervisor_id' => $this->supervisorDueno->id,
            'asignado_por_id' => $this->vicedecano->id,
            'facultad' => 'Facultad de Ciencias y Tecnología',
            'estado' => 'activa',
            'fecha_asignacion' => now(),
        ]);

        CurriculumVitae::create([
            'usuario_id' => $this->alumnoDueno->id,
            'titulo_cv' => 'CV Dueño',
            'nombre_completo' => 'Alumno Dueño',
            'estado' => 'activo',
        ]);

        Portafolio::create([
            'usuario_id' => $this->alumnoDueno->id,
            'titulo' => 'GitHub Dueño',
            'link_portafolio' => 'https://github.com/alumno-dueno',
        ]);

        $this->reporteDueno = Reporte::create([
            'user_id' => $this->alumnoDueno->id,
            'pasante_id' => $this->pasanteDueno->id,
            'area_pasantia' => 'Sistemas',
            'nombre_pasante' => 'Alumno Dueño',
            'mes' => 'Febrero',
            'fecha_inicio' => '2026-02-01',
            'fecha_fin' => '2026-02-28',
            'objetivo' => 'Objetivo B1',
            'estado' => 'Enviado',
        ]);

        $this->informeDueno = InformeFinal::create([
            'user_id' => $this->alumnoDueno->id,
            'pasante_id' => $this->pasanteDueno->id,
            'nombre_pasante' => 'Alumno Dueño',
            'institucion' => 'UGB Demo',
            'presentacion' => 'Pres',
            'generalidades' => 'Gen',
            'procedimiento_pasantia' => 'Proc',
            'descripcion_empresa' => 'Emp',
            'descripcion_pasantia' => 'Desc',
            'estado' => 'Enviado',
        ]);

        $this->hdrSupervisorDueno = $this->authHeaders($this->supervisorDueno);
        $this->hdrSupervisorAjeno = $this->authHeaders($this->supervisorAjeno);
        $this->hdrVicedecano = $this->authHeaders($this->vicedecano);
        $this->hdrAlumnoAjeno = $this->authHeaders($this->alumnoAjeno);
    }

    private function crearUsuario(string $correo, string $rol, string $nombres, string $apellidos): User
    {
        $user = User::create([
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'correo_institucional' => $correo,
            'password' => Hash::make('ClaveDemo123#'),
            'rol' => $rol,
            'estado' => 'activo',
        ]);
        if (in_array($rol, ['supervisor', 'vice_decano'], true)) {
            PersonalAdministrativo::create([
                'user_id' => $user->id,
                'nombres' => $nombres,
                'apellidos' => $apellidos,
                'correo_institucional' => $correo,
                'cargo' => $rol,
                'rol' => $rol,
                'estado' => 'activo',
                'facultad' => 'Facultad de Ciencias y Tecnología',
            ]);
        } elseif ($rol === 'estudiante' && $correo !== 'alumno.dueno@ugb.edu.sv') {
            Estudiante::create([
                'codigo_estudiante' => 'SM'.str_pad((string) $user->id, 6, '0', STR_PAD_LEFT),
                'nombres' => $nombres,
                'apellidos' => $apellidos,
                'correo_principal' => $correo,
                'correo_secundario' => $correo,
                'es_estudiante_activo' => true,
                'carrera' => 'Sistemas',
            ]);
        }

        return $user;
    }

    private function authHeaders(User $user): array
    {
        return ['Authorization' => 'Bearer '.JwtService::generarToken($user)];
    }

    public function test_jwt_middleware_rechaza_usuario_desactivado_y_personal_administrativo_inactivo(): void
    {
        $alumnoInactivo = $this->crearUsuario('alumno.inactivo@ugb.edu.sv', 'estudiante', 'Alu', 'Inactivo');
        $tokenAlumno = JwtService::generarToken($alumnoInactivo);
        $alumnoInactivo->update(['estado' => 'inactivo']);

        $this->withHeader('Authorization', 'Bearer '.$tokenAlumno)
            ->getJson('/api/pasante/estado')
            ->assertStatus(403);

        $supInactivo = $this->crearUsuario('sup.inactivo@ugb.edu.sv', 'supervisor', 'Sup', 'Inactivo');
        $tokenSup = JwtService::generarToken($supInactivo);
        PersonalAdministrativo::where('user_id', $supInactivo->id)->update(['estado' => 'inactivo']);

        $this->withHeader('Authorization', 'Bearer '.$tokenSup)
            ->getJson('/api/supervision/resumen')
            ->assertStatus(403);

        $this->withHeader('Authorization', 'Bearer '.$tokenSup)
            ->getJson('/api/reportes')
            ->assertStatus(403);
    }

    public function test_rutas_de_lectura_y_listados_respetan_regla_central(): void
    {
        $rutasLecturaRecurso = [
            "/api/pasante/estado?user_id={$this->alumnoDueno->id}",
            "/api/cv/obtener/{$this->alumnoDueno->id}",
            "/api/portafolio/obtener/{$this->alumnoDueno->id}",
            "/api/reportes/{$this->reporteDueno->id}",
            "/api/informes-finales/{$this->informeDueno->id}",
            "/api/reportes?user_id={$this->alumnoDueno->id}",
            "/api/reportes?pasante_id={$this->pasanteDueno->id}",
            "/api/informes-finales?user_id={$this->alumnoDueno->id}",
        ];

        foreach ($rutasLecturaRecurso as $ruta) {
            $this->withHeaders($this->hdrSupervisorDueno)->getJson($ruta)->assertStatus(200);
            $this->withHeaders($this->hdrVicedecano)->getJson($ruta)->assertStatus(200);
            $this->withHeaders($this->hdrSupervisorAjeno)->getJson($ruta)->assertStatus(403);
            $this->withHeaders($this->hdrAlumnoAjeno)->getJson($ruta)->assertStatus(403);
        }

        // Expediente: supervisor ajeno recibe 404 unificado (no revela existencia); estudiante sin permiso recibe 403
        $rutaExpediente = "/api/supervision/estudiantes/{$this->pasanteDueno->id}";
        $this->withHeaders($this->hdrSupervisorDueno)->getJson($rutaExpediente)->assertStatus(200);
        $this->withHeaders($this->hdrVicedecano)->getJson($rutaExpediente)->assertStatus(200);
        $this->withHeaders($this->hdrSupervisorAjeno)->getJson($rutaExpediente)->assertStatus(404);
        $this->withHeaders($this->hdrAlumnoAjeno)->getJson($rutaExpediente)->assertStatus(403);

        // Listados sin filtro: supervisor ajeno ve 0 elementos del alumno dueño
        $this->withHeaders($this->hdrSupervisorAjeno)
            ->getJson('/api/reportes')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data')
            ->assertJsonCount(0, 'informes_finales');

        $this->withHeaders($this->hdrSupervisorAjeno)
            ->getJson('/api/informes-finales')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        $this->withHeaders($this->hdrSupervisorDueno)
            ->getJson('/api/reportes')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data')
            ->assertJsonCount(1, 'informes_finales');

        $this->withHeaders($this->hdrSupervisorDueno)
            ->getJson('/api/informes-finales')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');

        $this->withHeaders($this->hdrAlumnoAjeno)
            ->getJson('/api/reportes')
            ->assertStatus(200)
            ->assertJsonCount(0, 'data');

        $this->withHeaders($this->hdrVicedecano)
            ->getJson('/api/reportes')
            ->assertStatus(200)
            ->assertJsonCount(1, 'data');
    }

    public function test_supervisor_no_crea_reportes_ni_informes_por_alumno_y_solo_notifica_asignados(): void
    {
        $payloadReporte = [
            'user_id' => $this->alumnoDueno->id,
            'area_pasantia' => 'Sistemas',
            'nombre_pasante' => 'Alumno Dueño',
            'mes' => 'Marzo',
            'fecha_inicio' => '2026-03-01',
            'fecha_fin' => '2026-03-31',
            'objetivo' => 'Intento de suplantación',
            'actividades' => [
                ['actividad' => 'Act 1', 'fecha' => '2026-03-05', 'resultado_aprendizaje' => 'Res 1'],
            ],
        ];

        $this->withHeaders($this->hdrSupervisorDueno)->postJson('/api/reportes', $payloadReporte)->assertStatus(403);
        $this->withHeaders($this->hdrSupervisorAjeno)->postJson('/api/reportes', $payloadReporte)->assertStatus(403);
        $this->withHeaders($this->hdrAlumnoAjeno)->postJson('/api/reportes', $payloadReporte)->assertStatus(403);

        $payloadInforme = [
            'user_id' => $this->alumnoDueno->id,
            'institucion' => 'Empresa',
            'presentacion' => 'P',
            'generalidades' => 'G',
            'procedimiento_pasantia' => 'PP',
            'descripcion_empresa' => 'DE',
            'descripcion_pasantia' => 'DP',
        ];

        $this->withHeaders($this->hdrSupervisorDueno)->postJson('/api/informes-finales', $payloadInforme)->assertStatus(403);
        $this->withHeaders($this->hdrSupervisorAjeno)->postJson('/api/informes-finales', $payloadInforme)->assertStatus(403);
        $this->withHeaders($this->hdrAlumnoAjeno)->postJson('/api/informes-finales', $payloadInforme)->assertStatus(403);

        // Notificaciones: supervisor dueño sí notifica a asignado; ajeno y estudiante ajeno reciben 403; vicedecano 201
        $notifDueno = ['user_id' => $this->alumnoDueno->id, 'titulo' => 'Aviso', 'mensaje' => 'Revisar entrega'];
        $this->withHeaders($this->hdrSupervisorDueno)->postJson('/api/notificaciones', $notifDueno)->assertStatus(201);
        $this->withHeaders($this->hdrVicedecano)->postJson('/api/notificaciones', $notifDueno)->assertStatus(201);
        $this->withHeaders($this->hdrSupervisorAjeno)->postJson('/api/notificaciones', $notifDueno)->assertStatus(403);
        $this->withHeaders($this->hdrAlumnoAjeno)->postJson('/api/notificaciones', $notifDueno)->assertStatus(403);

        // Supervisor dueño tampoco puede notificar a alumno ajeno
        $this->withHeaders($this->hdrSupervisorDueno)
            ->postJson('/api/notificaciones', ['user_id' => $this->alumnoAjeno->id, 'titulo' => 'Aviso', 'mensaje' => 'No asignado'])
            ->assertStatus(403);
    }

    public function test_revision_de_estados_y_rutas_supervision_por_los_cinco_actores(): void
    {
        // Cambio de estado en rutas heredadas y de supervisión
        $this->withHeaders($this->hdrSupervisorAjeno)->patchJson("/api/reportes/{$this->reporteDueno->id}/estado", ['estado' => 'Aprobado'])->assertStatus(403);
        $this->withHeaders($this->hdrAlumnoAjeno)->patchJson("/api/reportes/{$this->reporteDueno->id}/estado", ['estado' => 'Aprobado'])->assertStatus(403);
        $this->withHeaders($this->hdrSupervisorDueno)->patchJson("/api/reportes/{$this->reporteDueno->id}/estado", ['estado' => 'En revisión'])->assertStatus(200);
        $this->withHeaders($this->hdrVicedecano)->patchJson("/api/reportes/{$this->reporteDueno->id}/estado", ['estado' => 'Aprobado'])->assertStatus(200);

        $this->withHeaders($this->hdrSupervisorAjeno)->patchJson("/api/informes-finales/{$this->informeDueno->id}/estado", ['estado' => 'En revisión'])->assertStatus(403);
        $this->withHeaders($this->hdrAlumnoAjeno)->patchJson("/api/informes-finales/{$this->informeDueno->id}/estado", ['estado' => 'En revisión'])->assertStatus(403);
        $this->withHeaders($this->hdrSupervisorDueno)->patchJson("/api/informes-finales/{$this->informeDueno->id}/estado", ['estado' => 'En revisión'])->assertStatus(200);

        $this->withHeaders($this->hdrSupervisorAjeno)->patchJson("/api/supervision/estudiantes/{$this->pasanteDueno->id}/estado", ['estado' => 'completada'])->assertStatus(403);
        $this->withHeaders($this->hdrAlumnoAjeno)->patchJson("/api/supervision/estudiantes/{$this->pasanteDueno->id}/estado", ['estado' => 'completada'])->assertStatus(403);
        // FASE 3: el cambio manual de estado queda restringido exclusivamente a vice_decano
        $this->withHeaders($this->hdrSupervisorDueno)->patchJson("/api/supervision/estudiantes/{$this->pasanteDueno->id}/estado", ['estado' => 'completada'])->assertStatus(403);
        $this->withHeaders($this->hdrVicedecano)->patchJson("/api/supervision/estudiantes/{$this->pasanteDueno->id}/estado", ['estado' => 'en_proceso'])->assertStatus(200);

        // Endpoints exclusivos de Vicedecano
        $this->withHeaders($this->hdrSupervisorDueno)->getJson('/api/supervision/supervisores')->assertStatus(403);
        $this->withHeaders($this->hdrSupervisorAjeno)->getJson('/api/supervision/pasantes-asignacion')->assertStatus(403);
        $this->withHeaders($this->hdrAlumnoAjeno)->getJson('/api/supervision/supervisores')->assertStatus(403);
        $this->withHeaders($this->hdrVicedecano)->getJson('/api/supervision/supervisores')->assertStatus(200);
        $this->withHeaders($this->hdrVicedecano)->getJson('/api/supervision/pasantes-asignacion')->assertStatus(200);
    }
}
