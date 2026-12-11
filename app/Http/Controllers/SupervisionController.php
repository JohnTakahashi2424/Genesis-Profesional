<?php

namespace App\Http\Controllers;

use App\Models\AsignacionSupervision;
use App\Models\CurriculumVitae;
use App\Models\FotoPerfil;
use App\Models\InformeFinal;
use App\Models\Notificacion;
use App\Models\Pasante;
use App\Models\PersonalAdministrativo;
use App\Models\Reporte;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class SupervisionController extends Controller
{
    /**
     * Resumen general de supervisión y métricas para el panel principal.
     * GET /api/supervision/resumen
     */
    public function resumen(Request $request): JsonResponse
    {
        if ($error = $this->verificarAccesoSupervision($request)) {
            return $error;
        }

        $authUserId = (int) $this->obtenerUsuarioIdJwt($request);
        $esVicedecano = $this->esRolVicedecano($request);

        if ($esVicedecano) {
            $agregados = DB::table('pasantes as p')
                ->selectRaw("COUNT(*) AS total_asignados, COALESCE(SUM(CASE WHEN LOWER(TRIM(COALESCE(p.estado, ''))) = 'completada' THEN 1 ELSE 0 END), 0) AS finalizados")
                ->first();

            $reportesPendientes = Reporte::whereIn('estado', ['Enviado', 'En revisión', 'Observado'])->count();
            $informesPendientes = InformeFinal::whereIn('estado', ['Enviado', 'En revisión', 'Observado'])->count();
        } else {
            $agregados = DB::table('asignaciones_supervision as a')
                ->join('pasantes as p', 'p.id', '=', 'a.pasante_id')
                ->where('a.supervisor_id', $authUserId)
                ->where('a.estado', 'activa')
                ->selectRaw("COUNT(*) AS total_asignados, COALESCE(SUM(CASE WHEN LOWER(TRIM(COALESCE(p.estado, ''))) = 'completada' THEN 1 ELSE 0 END), 0) AS finalizados")
                ->first();

            $reportesPendientes = (int) DB::table('reportes as r')
                ->join('asignaciones_supervision as a', function ($join) use ($authUserId) {
                    $join->on('a.pasante_id', '=', 'r.pasante_id')
                        ->where('a.supervisor_id', '=', $authUserId)
                        ->where('a.estado', '=', 'activa');
                })
                ->whereIn('r.estado', ['Enviado', 'En revisión', 'Observado'])
                ->count();

            $informesPendientes = (int) DB::table('informes_finales as i')
                ->join('asignaciones_supervision as a', function ($join) use ($authUserId) {
                    $join->on('a.pasante_id', '=', 'i.pasante_id')
                        ->where('a.supervisor_id', '=', $authUserId)
                        ->where('a.estado', '=', 'activa');
                })
                ->whereIn('i.estado', ['Enviado', 'En revisión', 'Observado'])
                ->count();
        }

        $totalAsignados = (int) ($agregados->total_asignados ?? 0);
        $finalizados = min($totalAsignados, max(0, (int) ($agregados->finalizados ?? 0)));
        $resumen = $this->formatearMetricasResumen($totalAsignados, $finalizados);

        $respuesta = [
            'exito' => true,
            'perfil' => $this->obtenerPerfilAdministrativo($request, $authUserId, $this->obtenerRolUsuarioJwt($request)),
            'resumen' => $resumen,
            'pendientes_revision' => [
                'reportes' => $reportesPendientes,
                'informes_finales' => $informesPendientes,
            ],
        ];

        if ($esVicedecano) {
            $respuesta['gestion_vicedecano'] = [
                'total_supervisores_activos' => $this->contarSupervisoresActivos(),
                'total_pasantes_sistema' => $totalAsignados,
                'sin_asignar' => (int) DB::table('pasantes as p')
                    ->leftJoin('asignaciones_supervision as a', function ($join) {
                        $join->on('a.pasante_id', '=', 'p.id')
                            ->where('a.estado', '=', 'activa');
                    })
                    ->whereNull('a.id')
                    ->count(),
            ];
        }

        return response()->json($respuesta);
    }

    /**
     * Lista de estudiantes pasantes asignados al supervisor (o todos para Vicedecano).
     * GET /api/supervision/estudiantes
     */
    public function estudiantes(Request $request): JsonResponse
    {
        if ($error = $this->verificarAccesoSupervision($request)) {
            return $error;
        }

        $authUserId = (int) $this->obtenerUsuarioIdJwt($request);
        $esVicedecano = $this->esRolVicedecano($request);

        $query = $this->consultaPasantesAutorizados($request, $authUserId, $esVicedecano);

        if ($esVicedecano && $request->filled('supervisor_id')) {
            $supFiltroId = (int) $request->query('supervisor_id');
            $query->whereHas('asignacionActiva', fn ($q) => $q->where('supervisor_id', $supFiltroId));
        }

        $pasantes = $query->orderByDesc('updated_at')->get();
        $listado = $pasantes->map(fn (Pasante $pasante) => $this->formatearResumenPasante($pasante));

        $search = mb_strtolower(trim((string) $request->query('search', '')));
        if ($search !== '') {
            $listado = $listado->filter(function (array $item) use ($search) {
                $haystack = mb_strtolower(implode(' ', [
                    $item['nombre_completo'],
                    $item['codigo_estudiante'] ?? '',
                    $item['correo'] ?? '',
                    $item['carrera'] ?? '',
                    $item['area'] ?? '',
                    $item['supervisor_nombre'] ?? '',
                ]));
                return str_contains($haystack, $search);
            });
        }

        $estadoFiltro = strtolower(trim((string) $request->query('estado', 'todos')));
        if ($estadoFiltro === 'finalizado' || $estadoFiltro === 'finalizados') {
            $listado = $listado->filter(fn (array $item) => $item['finalizado'] === true);
        } elseif ($estadoFiltro === 'en_proceso') {
            $listado = $listado->filter(fn (array $item) => $item['finalizado'] === false);
        }

        return response()->json([
            'exito' => true,
            'data' => $listado->values()->all(),
        ]);
    }

    /**
     * Expediente detallado de un estudiante asignado.
     * GET /api/supervision/estudiantes/{pasanteId}
     */
    public function mostrarEstudiante(Request $request, $pasanteId): JsonResponse
    {
        if ($error = $this->verificarAccesoSupervision($request)) {
            return $error;
        }

        $authUserId = (int) $this->obtenerUsuarioIdJwt($request);
        $esVicedecano = $this->esRolVicedecano($request);

        $pasante = Pasante::with([
            'user.fotoPerfil:id,user_id,hash,updated_at',
            'estudiante',
            'curriculumVitae',
            'reportes' => fn ($q) => $q->withCount('actividades')->orderByDesc('created_at'),
            'informesFinales' => fn ($q) => $q->withCount('reportes')->orderByDesc('created_at'),
            'asignacionActiva.supervisor',
            'asignacionesSupervision.supervisor',
            'asignacionesSupervision.asignadoPor',
        ])->find($pasanteId);

        if ($pasante === null) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Pasante no encontrado.',
            ], 404);
        }

        if (!$this->puedeSupervisarPasante($request, $pasante)) {
            return $this->respuestaNoAutorizado('No tienes autorización para consultar el expediente de este pasante.');
        }

        $resumen = $this->formatearResumenPasante($pasante);
        $cv = $pasante->curriculumVitae;

        return response()->json([
            'exito' => true,
            'data' => array_merge($resumen, [
                'cv' => $cv ? [
                    'id' => $cv->id,
                    'titulo_cv' => $cv->titulo_cv,
                    'profesion' => $cv->profesion,
                    'url_publica' => $cv->url_publica,
                    'estado' => $cv->estado,
                    'updated_at' => optional($cv->updated_at)->toISOString(),
                ] : null,
                'reportes' => $pasante->reportes->map(fn (Reporte $rep) => [
                    'id' => $rep->id,
                    'mes' => $rep->mes,
                    'periodo' => $rep->periodo,
                    'area_pasantia' => $rep->area_pasantia,
                    'estado' => $rep->estado,
                    'actividades_desarrolladas' => $rep->actividades_count ?? $rep->actividades_desarrolladas,
                    'objetivo' => $rep->objetivo,
                    'created_at' => optional($rep->created_at)->toISOString(),
                ])->values()->all(),
                'informes_finales' => $pasante->informesFinales->map(fn (InformeFinal $inf) => [
                    'id' => $inf->id,
                    'institucion' => $inf->institucion,
                    'estado' => $inf->estado,
                    'total_reportes_adjuntos' => $inf->reportes_count ?? $inf->total_reportes_adjuntos,
                    'presupuesto_total' => (float) $inf->presupuesto_total,
                    'created_at' => optional($inf->created_at)->toISOString(),
                ])->values()->all(),
                'historial_asignaciones' => $pasante->asignacionesSupervision
                    ->sortByDesc('id')
                    ->map(fn (AsignacionSupervision $asig) => [
                        'id' => $asig->id,
                        'supervisor_id' => $asig->supervisor_id,
                        'supervisor_nombre' => $asig->supervisor
                            ? trim("{$asig->supervisor->nombres} {$asig->supervisor->apellidos}")
                            : 'No disponible',
                        'asignado_por_nombre' => $asig->asignadoPor
                            ? trim("{$asig->asignadoPor->nombres} {$asig->asignadoPor->apellidos}")
                            : null,
                        'estado' => $asig->estado,
                        'observaciones' => $asig->observaciones,
                        'fecha_asignacion' => optional($asig->fecha_asignacion)->toISOString(),
                    ])->values()->all(),
            ]),
        ]);
    }

    /**
     * Vista consolidada de progreso académico de los estudiantes asignados.
     * GET /api/supervision/progreso
     */
    public function progreso(Request $request): JsonResponse
    {
        if ($error = $this->verificarAccesoSupervision($request)) {
            return $error;
        }

        $authUserId = (int) $this->obtenerUsuarioIdJwt($request);
        $esVicedecano = $this->esRolVicedecano($request);

        $pasantes = $this->consultaPasantesAutorizados($request, $authUserId, $esVicedecano)
            ->orderByDesc('updated_at')
            ->get();

        $detalle = $pasantes->map(fn (Pasante $p) => $this->formatearResumenPasante($p))->values();
        $total = $detalle->count();
        $promedio = $total > 0 ? (int) round($detalle->avg('progreso_porcentaje')) : 0;
        $completados = $detalle->where('finalizado', true)->count();

        return response()->json([
            'exito' => true,
            'estadisticas' => [
                'total_estudiantes' => $total,
                'promedio_progreso' => $promedio,
                'completados' => $completados,
                'en_curso' => $total - $completados,
            ],
            'data' => $detalle->all(),
        ]);
    }

    /**
     * Reportes mensuales e informes finales de los estudiantes asignados.
     * GET /api/supervision/reportes
     */
    public function reportes(Request $request): JsonResponse
    {
        if ($error = $this->verificarAccesoSupervision($request)) {
            return $error;
        }

        $authUserId = (int) $this->obtenerUsuarioIdJwt($request);
        $esVicedecano = $this->esRolVicedecano($request);

        $pasantes = $this->consultaPasantesAutorizados($request, $authUserId, $esVicedecano)->get();
        $pasanteIds = $pasantes->pluck('id')->all();

        if (empty($pasanteIds)) {
            return response()->json([
                'exito' => true,
                'reportes' => [],
                'informes_finales' => [],
            ]);
        }

        $estadoFiltro = trim((string) $request->query('estado', ''));
        $search = mb_strtolower(trim((string) $request->query('search', '')));

        $reportesQuery = Reporte::with(['actividades', 'pasante.estudiante', 'pasante.user'])
            ->withCount('actividades')
            ->whereIn('pasante_id', $pasanteIds)
            ->orderByDesc('created_at');

        $informesQuery = InformeFinal::with(['reportes', 'pasante.estudiante', 'pasante.user'])
            ->withCount('reportes')
            ->whereIn('pasante_id', $pasanteIds)
            ->orderByDesc('created_at');

        if ($estadoFiltro !== '' && $estadoFiltro !== 'Todos') {
            $reportesQuery->where('estado', $estadoFiltro);
            $informesQuery->where('estado', $estadoFiltro);
        }

        $reportes = $reportesQuery->get()->map(function (Reporte $rep) {
            return [
                'id' => $rep->id,
                'pasante_id' => $rep->pasante_id,
                'user_id' => $rep->user_id,
                'nombre_pasante' => $rep->nombre_pasante ?: $this->nombreDesdePasante($rep->pasante),
                'codigo_estudiante' => $rep->pasante?->estudiante?->codigo_estudiante,
                'area_pasantia' => $rep->area_pasantia,
                'mes' => $rep->mes,
                'periodo' => $rep->periodo,
                'objetivo' => $rep->objetivo,
                'estado' => $rep->estado,
                'actividades_desarrolladas' => $rep->actividades_count ?? $rep->actividades_desarrolladas,
                'evidencias' => $rep->evidencias ?? [],
                'created_at' => optional($rep->created_at)->toISOString(),
            ];
        });

        $informes = $informesQuery->get()->map(function (InformeFinal $inf) {
            return [
                'id' => $inf->id,
                'pasante_id' => $inf->pasante_id,
                'user_id' => $inf->user_id,
                'nombre_pasante' => $inf->nombre_pasante ?: $this->nombreDesdePasante($inf->pasante),
                'codigo_estudiante' => $inf->pasante?->estudiante?->codigo_estudiante,
                'institucion' => $inf->institucion,
                'estado' => $inf->estado,
                'total_reportes_adjuntos' => $inf->reportes_count ?? $inf->total_reportes_adjuntos,
                'presupuesto_total' => (float) $inf->presupuesto_total,
                'created_at' => optional($inf->created_at)->toISOString(),
            ];
        });

        if ($search !== '') {
            $reportes = $reportes->filter(function (array $item) use ($search) {
                $texto = mb_strtolower(implode(' ', [
                    $item['nombre_pasante'],
                    $item['codigo_estudiante'] ?? '',
                    $item['mes'] ?? '',
                    $item['area_pasantia'] ?? '',
                    $item['objetivo'] ?? '',
                ]));
                return str_contains($texto, $search);
            });
            $informes = $informes->filter(function (array $item) use ($search) {
                $texto = mb_strtolower(implode(' ', [
                    $item['nombre_pasante'],
                    $item['codigo_estudiante'] ?? '',
                    $item['institucion'] ?? '',
                ]));
                return str_contains($texto, $search);
            });
        }

        return response()->json([
            'exito' => true,
            'reportes' => $reportes->values()->all(),
            'informes_finales' => $informes->values()->all(),
        ]);
    }

    /**
     * Cambia el estado de un reporte verificando pertenencia al supervisor asignado.
     * PATCH /api/supervision/reportes/{id}/estado
     */
    public function cambiarEstadoReporte(Request $request, $id): JsonResponse
    {
        if ($error = $this->verificarAccesoSupervision($request)) {
            return $error;
        }

        $reporte = Reporte::with('pasante')->find($id);
        if ($reporte === null) {
            return response()->json(['exito' => false, 'mensaje' => 'Reporte no encontrado.'], 404);
        }

        if (!$this->puedeSupervisarPasante($request, $reporte->pasante)) {
            return $this->respuestaNoAutorizado('No tienes autorización para revisar reportes de este pasante.');
        }

        return app(ReporteController::class)->cambiarEstado($request, $id);
    }

    /**
     * Cambia el estado de un informe final verificando pertenencia al supervisor y
     * sincroniza el ciclo del pasante cuando es aprobado.
     * PATCH /api/supervision/informes-finales/{id}/estado
     */
    public function cambiarEstadoInformeFinal(Request $request, $id): JsonResponse
    {
        if ($error = $this->verificarAccesoSupervision($request)) {
            return $error;
        }

        $informe = InformeFinal::with('pasante')->find($id);
        if ($informe === null) {
            return response()->json(['exito' => false, 'mensaje' => 'Informe final no encontrado.'], 404);
        }

        if (!$this->puedeSupervisarPasante($request, $informe->pasante)) {
            return $this->respuestaNoAutorizado('No tienes autorización para revisar el informe final de este pasante.');
        }

        $respuesta = app(InformeFinalController::class)->cambiarEstado($request, $id);

        if ($respuesta->getStatusCode() === 200 && $informe->pasante !== null) {
            $nuevoEstado = $request->input('estado');
            if ($nuevoEstado === 'Aprobado') {
                $informe->pasante->update([
                    'estado' => 'completada',
                    'fase_actual' => 'Fase 4',
                    'fase3_practicas' => 'completado',
                    'fase4_informe_final' => 'completado',
                ]);
            } elseif (in_array($nuevoEstado, ['En revisión', 'Observado', 'Enviado'], true)) {
                $informe->pasante->update([
                    'estado' => 'en_proceso',
                    'fase4_informe_final' => 'en_revision',
                ]);
            }
        }

        return $respuesta;
    }

    /**
     * Permite al supervisor o vicedecano actualizar el estado de ciclo del pasante.
     * PATCH /api/supervision/estudiantes/{pasanteId}/estado
     */
    public function actualizarEstadoPasante(Request $request, $pasanteId): JsonResponse
    {
        if ($error = $this->verificarAccesoVicedecano($request)) {
            return $error;
        }

        $validator = Validator::make($request->all(), [
            'estado' => 'required|string|in:en_proceso,completada',
            'horas_aprobadas' => 'nullable|numeric|min:0|max:2000',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Datos inválidos para actualizar el estado del pasante.',
                'errores' => $validator->errors(),
            ], 422);
        }

        $pasante = Pasante::find($pasanteId);
        if ($pasante === null) {
            return response()->json(['exito' => false, 'mensaje' => 'Pasante no encontrado.'], 404);
        }

        if (!$this->puedeSupervisarPasante($request, $pasante)) {
            return $this->respuestaNoAutorizado('No tienes autorización para actualizar este pasante.');
        }

        $nuevoEstado = $request->input('estado');
        $datosActualizar = ['estado' => $nuevoEstado];

        if ($nuevoEstado === 'completada') {
            $datosActualizar['fase_actual'] = 'Fase 4';
            $datosActualizar['fase4_informe_final'] = 'completado';
        } elseif ($pasante->fase4_informe_final === 'completado') {
            $datosActualizar['fase4_informe_final'] = 'en_revision';
        }

        if ($request->filled('horas_aprobadas')) {
            $datosActualizar['horas_aprobadas'] = $request->input('horas_aprobadas');
        }

        $pasante->update($datosActualizar);

        return response()->json([
            'exito' => true,
            'mensaje' => 'Estado del pasante actualizado correctamente.',
            'data' => $this->formatearResumenPasante($pasante->fresh(['user', 'estudiante', 'supervisor', 'curriculumVitae', 'reportes', 'informesFinales', 'asignacionActiva'])),
        ]);
    }

    /**
     * Lista de supervisores activos y su carga actual (exclusivo para Vicedecano).
     * GET /api/supervision/supervisores
     */
    public function supervisores(Request $request): JsonResponse
    {
        if ($error = $this->verificarAccesoVicedecano($request)) {
            return $error;
        }

        $supervisores = $this->obtenerSupervisoresDisponibles();

        return response()->json([
            'exito' => true,
            'data' => $supervisores,
        ]);
    }

    /**
     * Lista todos los pasantes (y estudiantes registrados sin ficha pasante aún) para
     * que el Vicedecano pueda asignarlos a un supervisor.
     * GET /api/supervision/pasantes-asignacion
     */
    public function pasantesParaAsignacion(Request $request): JsonResponse
    {
        if ($error = $this->verificarAccesoVicedecano($request)) {
            return $error;
        }

        $this->sincronizarEstudiantesRegistradosComoPasantes();

        $pasantes = Pasante::with([
            'user.fotoPerfil:id,user_id,hash,updated_at',
            'estudiante',
            'curriculumVitae',
            'reportes',
            'informesFinales',
            'asignacionActiva.supervisor',
        ])
            ->orderByRaw("CASE WHEN EXISTS (SELECT 1 FROM asignaciones_supervision a WHERE a.pasante_id = pasantes.id AND a.estado = 'activa') THEN 1 ELSE 0 END")
            ->orderByDesc('updated_at')
            ->get();

        $datos = $pasantes->map(fn (Pasante $pasante) => $this->formatearResumenPasante($pasante))->values();

        $filtro = strtolower(trim((string) $request->query('filtro', 'todos')));
        if ($filtro === 'sin_asignar') {
            $datos = $datos->filter(fn (array $item) => empty($item['supervisor_id']));
        } elseif ($filtro === 'asignados') {
            $datos = $datos->filter(fn (array $item) => !empty($item['supervisor_id']));
        }

        return response()->json([
            'exito' => true,
            'data' => $datos->values()->all(),
        ]);
    }

    /**
     * Asigna uno o varios pasantes a un supervisor activo (exclusivo para Vicedecano).
     * POST /api/supervision/asignar
     */
    public function asignar(Request $request): JsonResponse
    {
        if ($error = $this->verificarAccesoVicedecano($request)) {
            return $error;
        }

        $validator = Validator::make($request->all(), [
            'supervisor_id' => 'required|integer|exists:users,id',
            'pasante_id' => 'nullable|integer|exists:pasantes,id',
            'pasante_ids' => 'nullable|array|min:1',
            'pasante_ids.*' => 'integer|exists:pasantes,id',
            'observaciones' => 'nullable|string|max:500',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Datos inválidos para la asignación.',
                'errores' => $validator->errors(),
            ], 422);
        }

        $idsPasantes = collect($request->input('pasante_ids', []));
        if ($request->filled('pasante_id')) {
            $idsPasantes->push((int) $request->input('pasante_id'));
        }
        $idsPasantes = $idsPasantes->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values();

        if ($idsPasantes->isEmpty()) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Debes seleccionar al menos un pasante para asignar.',
            ], 422);
        }

        $supervisorUser = User::with('personalAdministrativo')->find((int) $request->input('supervisor_id'));
        if (!$this->esSupervisorActivoValido($supervisorUser)) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'El usuario seleccionado no corresponde a un supervisor activo.',
            ], 422);
        }

        $authUserId = (int) $this->obtenerUsuarioIdJwt($request);
        $facultad = $supervisorUser->personalAdministrativo?->facultad;
        $observaciones = $request->input('observaciones');
        $supervisorNombre = trim("{$supervisorUser->nombres} {$supervisorUser->apellidos}");

        $asignaciones = DB::transaction(function () use ($idsPasantes, $supervisorUser, $authUserId, $facultad, $observaciones) {
            $creadas = [];
            $pasantes = Pasante::with(['user', 'estudiante'])
                ->whereIn('id', $idsPasantes->all())
                ->lockForUpdate()
                ->get();

            foreach ($pasantes as $pasante) {
                AsignacionSupervision::where('pasante_id', $pasante->id)
                    ->where('estado', 'activa')
                    ->update(['estado' => 'reasignada']);

                $pasante->supervisor_id = $supervisorUser->id;
                $pasante->save();

                $asignacion = AsignacionSupervision::create([
                    'pasante_id' => $pasante->id,
                    'supervisor_id' => $supervisorUser->id,
                    'asignado_por_id' => $authUserId,
                    'facultad' => $facultad,
                    'estado' => 'activa',
                    'observaciones' => $observaciones,
                    'fecha_asignacion' => now(),
                ]);

                $creadas[] = $asignacion;
            }

            return ['creadas' => $creadas, 'pasantes' => $pasantes];
        });

        $this->notificarAsignaciones($asignaciones['pasantes'], $supervisorUser, $supervisorNombre, $authUserId);

        return response()->json([
            'exito' => true,
            'mensaje' => count($asignaciones['creadas']) === 1
                ? "Pasante asignado correctamente a {$supervisorNombre}."
                : count($asignaciones['creadas']) . " pasantes asignados correctamente a {$supervisorNombre}.",
            'total_asignados' => count($asignaciones['creadas']),
            'supervisor_id' => $supervisorUser->id,
        ]);
    }

    /**
     * Retira la asignación activa de un pasante (exclusivo para Vicedecano).
     * DELETE /api/supervision/asignaciones/{pasanteId}
     */
    public function desasignar(Request $request, $pasanteId): JsonResponse
    {
        if ($error = $this->verificarAccesoVicedecano($request)) {
            return $error;
        }

        $pasante = Pasante::find($pasanteId);
        if ($pasante === null) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Pasante no encontrado.',
            ], 404);
        }

        DB::transaction(function () use ($pasante) {
            AsignacionSupervision::where('pasante_id', $pasante->id)
                ->where('estado', 'activa')
                ->update(['estado' => 'finalizada']);

            $pasante->supervisor_id = null;
            $pasante->save();
        });

        return response()->json([
            'exito' => true,
            'mensaje' => 'Asignación de supervisión retirada correctamente.',
        ]);
    }

    // ─── Helpers privados ─────────────────────────────────────────

    private function verificarAccesoSupervision(Request $request): ?JsonResponse
    {
        if ($this->obtenerUsuarioIdJwt($request) === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        if (!$this->esUsuarioPrivilegiado($request)) {
            return $this->respuestaNoAutorizado('Solo el personal autorizado de supervisión o administración puede acceder a este módulo.');
        }

        return null;
    }

    private function verificarAccesoVicedecano(Request $request): ?JsonResponse
    {
        if ($error = $this->verificarAccesoSupervision($request)) {
            return $error;
        }

        if (!$this->esRolVicedecano($request)) {
            return $this->respuestaNoAutorizado('Esta acción está reservada exclusivamente para Vicedecanato o administración.');
        }

        return null;
    }

    private function esRolVicedecano(Request $request): bool
    {
        return $this->esAdminOVicedecano($request);
    }

    private function puedeSupervisarPasante(Request $request, ?Pasante $pasante): bool
    {
        if ($this->esAdminOVicedecano($request)) {
            return true;
        }

        if ($pasante === null) {
            return false;
        }

        $authUserId = (int) $this->obtenerUsuarioIdJwt($request);

        return AsignacionSupervision::where('pasante_id', $pasante->id)
            ->where('supervisor_id', $authUserId)
            ->where('estado', 'activa')
            ->exists();
    }

    private function consultaPasantesAutorizados(Request $request, int $authUserId, bool $esVicedecano)
    {
        $query = Pasante::with([
            'user.fotoPerfil:id,user_id,hash,updated_at',
            'estudiante',
            'curriculumVitae',
            'reportes',
            'informesFinales',
            'asignacionActiva.supervisor',
        ]);

        if (!$esVicedecano) {
            $query->whereHas('asignacionActiva', fn ($q) => $q->where('supervisor_id', $authUserId));
        }

        return $query;
    }

    private function esPasanteFinalizado(Pasante $pasante): bool
    {
        return strtolower(trim((string) $pasante->estado)) === 'completada';
    }

    private function formatearMetricasResumen(int $totalAsignados, int $finalizados): array
    {
        $total = max(0, $totalAsignados);
        $completados = $total > 0 ? min(max(0, $finalizados), $total) : 0;
        $enProceso = max(0, $total - $completados);

        $porcentajeFinalizados = $total > 0 ? (int) round(($completados / $total) * 100) : 0;
        $porcentajeEnProceso = $total > 0 ? max(0, 100 - $porcentajeFinalizados) : 0;

        return [
            'total_asignados' => $total,
            'en_proceso' => $enProceso,
            'finalizados' => $completados,
            'porcentaje_asignados' => $total > 0 ? 100 : 0,
            'porcentaje_en_proceso' => $porcentajeEnProceso,
            'porcentaje_finalizados' => $porcentajeFinalizados,
        ];
    }

    private function formatearResumenPasante(Pasante $pasante): array
    {
        $cv = $pasante->relationLoaded('curriculumVitae')
            ? $pasante->curriculumVitae
            : $pasante->curriculumVitae()->first();
        $reportes = $pasante->relationLoaded('reportes')
            ? $pasante->reportes
            : $pasante->reportes()->get(['id', 'estado']);
        $informes = $pasante->relationLoaded('informesFinales')
            ? $pasante->informesFinales
            : $pasante->informesFinales()->get(['id', 'estado', 'created_at']);

        $tieneCv = $cv !== null;
        $totalReportes = $reportes->count();
        $reportesAprobados = $reportes->filter(fn ($r) => strtolower((string) $r->estado) === 'aprobado')->count();
        $reportesPendientes = $reportes->filter(fn ($r) => strtolower((string) $r->estado) !== 'aprobado')->count();
        $ultimoInforme = $informes->sortByDesc('id')->first();
        $finalizado = $this->esPasanteFinalizado($pasante);

        $fase1 = $tieneCv ? 'completado' : ($pasante->fase1_curriculum ?: 'pendiente');
        $fase2 = ($totalReportes > 0 || $ultimoInforme !== null || $pasante->fase2_aceptado === 'completado')
            ? 'completado'
            : 'pendiente';
        $fase3 = ($ultimoInforme !== null || $finalizado || $pasante->fase3_practicas === 'completado')
            ? 'completado'
            : ($totalReportes > 0 ? 'en_revision' : 'pendiente');
        $fase4 = $finalizado
            ? 'completado'
            : ($ultimoInforme !== null ? 'en_revision' : 'pendiente');

        $progreso = 0;
        if ($fase1 === 'completado') {
            $progreso += 25;
        }
        if ($fase2 === 'completado') {
            $progreso += 25;
        }
        if ($fase3 === 'completado') {
            $progreso += 25;
        } elseif ($fase3 === 'en_revision') {
            $progreso += 15;
        }
        if ($fase4 === 'completado') {
            $progreso += 25;
        } elseif ($fase4 === 'en_revision') {
            $progreso += 15;
        }

        $faseActual = match (true) {
            $fase4 === 'completado' => 'Finalizado',
            $fase4 === 'en_revision' => 'Fase 4',
            $fase3 !== 'pendiente' => 'Fase 3',
            $fase2 === 'completado' => 'Fase 2',
            default => 'Fase 1',
        };

        $asignacionActiva = $pasante->relationLoaded('asignacionActiva')
            ? $pasante->asignacionActiva
            : $pasante->asignacionActiva()->with('supervisor')->first();
        $supervisorUser = $asignacionActiva?->supervisor;
        $supervisorNombre = $supervisorUser
            ? trim("{$supervisorUser->nombres} {$supervisorUser->apellidos}")
            : null;

        $fotoPerfil = $pasante->relationLoaded('user') && $pasante->user?->relationLoaded('fotoPerfil')
            ? $pasante->user->fotoPerfil
            : ($pasante->user_id
                ? FotoPerfil::select(['id', 'user_id', 'hash', 'updated_at'])->where('user_id', $pasante->user_id)->first()
                : null);

        return [
            'pasante_id' => $pasante->id,
            'user_id' => $pasante->user_id,
            'estudiante_id' => $pasante->estudiante_id,
            'codigo_estudiante' => $pasante->estudiante?->codigo_estudiante,
            'nombres' => $pasante->user?->nombres ?? $pasante->estudiante?->nombres ?? '',
            'apellidos' => $pasante->user?->apellidos ?? $pasante->estudiante?->apellidos ?? '',
            'nombre_completo' => $this->nombreDesdePasante($pasante),
            'correo' => $pasante->user?->correo_institucional ?? $pasante->estudiante?->correo_secundario,
            'foto_url' => $fotoPerfil?->urlVersionada(),
            'telefono' => $pasante->estudiante?->celular ?? $pasante->estudiante?->telefono,
            'carrera' => $pasante->estudiante?->carrera ?? $pasante->area,
            'area' => $pasante->area,
            'tipo_pasantia' => $pasante->tipo_pasantia,
            'estado' => $finalizado ? 'completada' : 'en_proceso',
            'finalizado' => $finalizado,
            'fase_actual' => $faseActual,
            'fases' => [
                'fase_1' => $fase1,
                'fase_2' => $fase2,
                'fase_3' => $fase3,
                'fase_4' => $fase4,
            ],
            'progreso_porcentaje' => min(100, $progreso),
            'horas_aprobadas' => (float) $pasante->horas_aprobadas,
            'supervisor_id' => $asignacionActiva?->supervisor_id,
            'supervisor_nombre' => $supervisorNombre,
            'tiene_cv' => $tieneCv,
            'cv_id' => $cv?->id,
            'total_reportes' => $totalReportes,
            'reportes_aprobados' => $reportesAprobados,
            'reportes_pendientes' => $reportesPendientes,
            'informe_final_id' => $ultimoInforme?->id,
            'informe_final_estado' => $ultimoInforme?->estado,
            'fecha_asignacion' => optional($asignacionActiva?->fecha_asignacion)->toISOString(),
        ];
    }

    private function nombreDesdePasante(?Pasante $pasante): string
    {
        if ($pasante === null) {
            return 'Pasante';
        }
        $nombreUser = trim(($pasante->user?->nombres ?? '') . ' ' . ($pasante->user?->apellidos ?? ''));
        if ($nombreUser !== '') {
            return $nombreUser;
        }
        $nombreEst = trim(($pasante->estudiante?->nombres ?? '') . ' ' . ($pasante->estudiante?->apellidos ?? ''));
        return $nombreEst !== '' ? $nombreEst : 'Pasante #' . $pasante->id;
    }

    private function obtenerPerfilAdministrativo(Request $request, int $userId, string $rol): array
    {
        $jwtDbUser = $request->attributes->get('jwt_db_user');
        $user = ($jwtDbUser instanceof User && (int) $jwtDbUser->id === $userId)
            ? $jwtDbUser
            : User::select(['id', 'nombres', 'apellidos', 'correo_institucional', 'rol'])
                ->with('personalAdministrativo:id,user_id,titulo,nombres,apellidos,correo_institucional,cargo,rol,estado,facultad,telefono')
                ->find($userId);

        $personal = $user?->relationLoaded('personalAdministrativo')
            ? $user->personalAdministrativo
            : null;

        if ($personal === null && $user !== null && !empty($user->correo_institucional)) {
            $personal = PersonalAdministrativo::whereRaw(
                'LOWER(TRIM(correo_institucional)) = ?',
                [strtolower(trim((string) $user->correo_institucional))]
            )->first();
        }

        $nombres = trim((string) ($user?->nombres ?? $personal?->nombres ?? ''));
        $apellidos = trim((string) ($user?->apellidos ?? $personal?->apellidos ?? ''));
        $titulo = trim((string) ($personal?->titulo ?? ''));
        $rolResuelto = $rol !== '' ? $rol : (string) ($personal?->rol ?? '');
        $cargo = match ($rolResuelto) {
            'vice_decano' => 'Vicedecano',
            'supervisor' => 'Supervisor',
            default => '',
        };

        $foto = FotoPerfil::select(['id', 'user_id', 'hash', 'updated_at'])
            ->where('user_id', $userId)
            ->first();

        return [
            'id' => $userId,
            'titulo' => $titulo,
            'nombres' => $nombres,
            'apellidos' => $apellidos,
            'nombre_completo' => trim("{$nombres} {$apellidos}"),
            'correo' => $user?->correo_institucional ?? $personal?->correo_institucional,
            'rol' => $rolResuelto,
            'cargo' => $cargo,
            'facultad' => trim((string) ($personal?->facultad ?? '')),
            'telefono' => $personal?->telefono,
            'foto_url' => $foto?->urlVersionada(),
        ];
    }

    private function contarSupervisoresActivos(): int
    {
        return (int) DB::table('users as u')
            ->join('personal_administrativo as pa', 'pa.user_id', '=', 'u.id')
            ->where('u.rol', 'supervisor')
            ->where('u.estado', 'activo')
            ->where('pa.rol', 'supervisor')
            ->where('pa.estado', 'activo')
            ->count();
    }

    private function obtenerSupervisoresDisponibles(): array
    {
        $registrosPersonal = PersonalAdministrativo::with('user')
            ->where('rol', 'supervisor')
            ->where('estado', 'activo')
            ->get();

        $conteosPorSupervisor = AsignacionSupervision::selectRaw('supervisor_id, COUNT(*) as total')
            ->where('estado', 'activa')
            ->groupBy('supervisor_id')
            ->pluck('total', 'supervisor_id');

        $fotosPorUsuario = FotoPerfil::select(['id', 'user_id', 'hash', 'updated_at'])
            ->get()
            ->keyBy('user_id');

        $procesadosUserIds = [];
        $resultado = [];

        foreach ($registrosPersonal as $per) {
            $user = $per->user;
            if ($user !== null) {
                if (strtolower((string) $user->estado) !== 'activo') {
                    continue;
                }
                $procesadosUserIds[$user->id] = true;
            }

            $userId = $user?->id;
            $resultado[] = [
                'personal_id' => $per->id,
                'user_id' => $userId,
                'nombres' => $user?->nombres ?? $per->nombres,
                'apellidos' => $user?->apellidos ?? $per->apellidos,
                'nombre_completo' => trim(($user?->nombres ?? $per->nombres) . ' ' . ($user?->apellidos ?? $per->apellidos)),
                'correo' => $per->correo_institucional,
                'facultad' => trim((string) ($per->facultad ?? '')),
                'telefono' => $per->telefono,
                'foto_url' => $userId ? $fotosPorUsuario->get($userId)?->urlVersionada() : null,
                'cuenta_registrada' => $userId !== null,
                'asignable' => $userId !== null,
                'total_pasantes_asignados' => $userId ? (int) ($conteosPorSupervisor[$userId] ?? 0) : 0,
            ];
        }

        // Incluir supervisores registrados en users aunque no estén en personal_administrativo
        $usuariosExtras = User::where('rol', 'supervisor')
            ->where('estado', 'activo')
            ->get();

        foreach ($usuariosExtras as $u) {
            if (isset($procesadosUserIds[$u->id])) {
                continue;
            }
            $resultado[] = [
                'personal_id' => null,
                'user_id' => $u->id,
                'nombres' => $u->nombres,
                'apellidos' => $u->apellidos,
                'nombre_completo' => trim("{$u->nombres} {$u->apellidos}"),
                'correo' => $u->correo_institucional,
                'facultad' => '',
                'telefono' => null,
                'foto_url' => $fotosPorUsuario->get($u->id)?->urlVersionada(),
                'cuenta_registrada' => true,
                'asignable' => true,
                'total_pasantes_asignados' => (int) ($conteosPorSupervisor[$u->id] ?? 0),
            ];
        }

        return $resultado;
    }

    private function sincronizarEstudiantesRegistradosComoPasantes(): void
    {
        $estudiantesUsuarios = User::with('estudiante')
            ->whereIn('rol', ['estudiante', 'pasante'])
            ->whereDoesntHave('pasante')
            ->get();

        foreach ($estudiantesUsuarios as $u) {
            $tieneCv = CurriculumVitae::where('usuario_id', $u->id)->exists();
            Pasante::create([
                'user_id' => $u->id,
                'estudiante_id' => $u->estudiante?->id,
                'area' => $u->estudiante?->carrera ?? 'Ingeniería en Sistemas y Redes Informáticas',
                'tipo_pasantia' => 'interna',
                'estado' => 'en_proceso',
                'fase_actual' => $tieneCv ? 'Fase 2' : 'Fase 1',
                'fase1_curriculum' => $tieneCv ? 'completado' : 'pendiente',
                'fase2_aceptado' => 'pendiente',
                'fase3_practicas' => 'pendiente',
                'fase4_informe_final' => 'pendiente',
                'horas_aprobadas' => 0,
            ]);
        }
    }

    private function esSupervisorActivoValido(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        if (strtolower(trim((string) $user->estado)) !== 'activo') {
            return false;
        }

        if (strtolower(trim((string) $user->rol)) !== 'supervisor') {
            return false;
        }

        $personal = $user->personalAdministrativo;
        if ($personal !== null && strtolower(trim((string) $personal->estado)) !== 'activo') {
            return false;
        }

        return true;
    }

    private function notificarAsignaciones($pasantes, User $supervisorUser, string $supervisorNombre, int $authUserId): void
    {
        $remitente = User::find($authUserId);
        $nombreVicedecano = $remitente
            ? trim("{$remitente->nombres} {$remitente->apellidos}")
            : 'Vicedecanato';

        foreach ($pasantes as $pasante) {
            try {
                if ($pasante->user_id) {
                    Notificacion::crearNotificacion(
                        (int) $pasante->user_id,
                        'Supervisor de pasantía asignado',
                        "{$supervisorNombre} ha sido asignado/a como tu supervisor de pasantías.",
                        [
                            'tipo' => 'proceso_pasantia',
                            'origen_tipo' => 'usuario',
                            'remitente_id' => $authUserId,
                            'remitente_nombre' => $nombreVicedecano,
                            'enlace' => '/pasante',
                        ]
                    );
                }

                $nombrePasante = $this->nombreDesdePasante($pasante);
                Notificacion::crearNotificacion(
                    (int) $supervisorUser->id,
                    'Nuevo pasante asignado',
                    "Se te ha asignado la supervisión de {$nombrePasante}.",
                    [
                        'tipo' => 'proceso_pasantia',
                        'origen_tipo' => 'usuario',
                        'remitente_id' => $authUserId,
                        'remitente_nombre' => $nombreVicedecano,
                        'enlace' => '/supervisor/estudiantes',
                    ]
                );
            } catch (\Throwable $e) {
                Log::warning('No se pudo emitir notificación de asignación: ' . $e->getMessage());
            }
        }
    }
}
