<?php

namespace App\Http\Controllers;

use App\Models\AccesoExpediente;
use App\Models\AreaPasantia;
use App\Models\AsignacionSupervision;
use App\Models\AuditoriaUsuario;
use App\Models\Empresa;
use App\Models\FotoPerfil;
use App\Models\InformeFinal;
use App\Models\Notificacion;
use App\Models\Pasante;
use App\Models\PersonalAdministrativo;
use App\Models\Portafolio;
use App\Models\Reporte;
use App\Models\User;
use App\Services\ExpedientePasanteService;
use App\Support\SafeFileResolver;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class SupervisionController extends Controller
{
    /**
     * Resumen general de supervisión y métricas para el panel principal.
     * GET /api/supervision/resumen
     */
    public function resumen(Request $request, ExpedientePasanteService $expedienteService): JsonResponse
    {
        if ($error = $this->verificarAccesoSupervision($request)) {
            return $error;
        }

        $authUserId = (int) $this->obtenerUsuarioIdJwt($request);
        $esVicedecano = $this->esRolVicedecano($request);

        $etagHash = $expedienteService->calcularEtagResumen($authUserId, $esVicedecano);
        if ($res304 = $this->responderSiNoModificado($request, $etagHash)) {
            return $res304;
        }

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

        $response = response()->json($respuesta);
        $response->setEtag($etagHash);

        return $response;
    }

    /**
     * Catálogos para los filtros de supervisión (áreas de pasantía y fases).
     * GET /api/supervision/catalogos
     */
    public function catalogos(Request $request, ExpedientePasanteService $expedienteService): JsonResponse
    {
        if ($error = $this->verificarAccesoSupervision($request)) {
            return $error;
        }

        return response()->json([
            'exito' => true,
            'data' => [
                'areas' => $expedienteService->areasActivas(),
                'areas_personalizadas' => $expedienteService->areasPersonalizadasExistentes(),
                'areas_filtro' => $expedienteService->areasParaFiltro(),
                'fases' => $expedienteService->catalogoFases(),
            ],
        ]);
    }

    /**
     * Lista paginada de estudiantes pasantes con asignación activa (100% filtrada en SQL).
     * GET /api/supervision/estudiantes
     */
    public function estudiantes(Request $request, ExpedientePasanteService $expedienteService): JsonResponse
    {
        if ($error = $this->verificarAccesoSupervision($request)) {
            return $error;
        }

        $authUserId = (int) $this->obtenerUsuarioIdJwt($request);
        $esVicedecano = $this->esRolVicedecano($request);

        if ($request->filled('supervisor_id') && ! $esVicedecano) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'No tienes permisos para filtrar por otro supervisor.',
            ], 403);
        }

        $validador = Validator::make($request->query(), [
            'search' => 'nullable|string|max:120',
            'area' => 'nullable|string|max:100',
            'fase' => 'nullable|string|max:40',
            'supervisor_id' => 'nullable|integer|min:1',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:50',
        ], [
            'per_page.max' => 'El parámetro per_page no puede superar 50 registros.',
            'per_page.min' => 'El parámetro per_page debe ser al menos 1.',
            'per_page.integer' => 'El parámetro per_page debe ser un número entero.',
            'page.min' => 'El parámetro page debe ser al menos 1.',
            'page.integer' => 'El parámetro page debe ser un número entero.',
            'supervisor_id.integer' => 'El parámetro supervisor_id debe ser un número entero.',
            'supervisor_id.min' => 'El parámetro supervisor_id debe ser mayor a 0.',
        ]);

        if ($validador->fails()) {
            return response()->json([
                'exito' => false,
                'mensaje' => $validador->errors()->first(),
                'errores' => $validador->errors(),
            ], 422);
        }

        $areaFiltro = $expedienteService->resolverFiltroArea($request->query('area'));
        if ($areaFiltro === false) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'El área de pasantía indicada no existe en el catálogo ni en registros vigentes.',
            ], 422);
        }

        $faseFiltro = $expedienteService->resolverFiltroFase($request->query('fase'));
        if ($faseFiltro === false) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'La fase de supervisión indicada no es válida.',
            ], 422);
        }

        $search = trim((string) $request->query('search', ''));
        $perPage = (int) ($request->query('per_page') ?: 15);
        $page = max(1, (int) ($request->query('page') ?: 1));
        $supervisorFiltroId = $esVicedecano && $request->filled('supervisor_id')
            ? (int) $request->query('supervisor_id')
            : null;
        $areaClaveEtag = $areaFiltro !== null
            ? ($areaFiltro['tipo'] === 'catalogo' ? $areaFiltro['area']->codigo : $areaFiltro['nombre'])
            : null;

        $etagHash = $expedienteService->calcularEtagListaEstudiantes($authUserId, $esVicedecano, [
            'search' => $search,
            'area' => $areaClaveEtag,
            'fase' => $faseFiltro['codigo'] ?? null,
            'supervisor_id' => $supervisorFiltroId,
            'page' => $page,
            'per_page' => $perPage,
        ]);

        if ($res304 = $this->responderSiNoModificado($request, $etagHash)) {
            return $res304;
        }

        $informeSql = $expedienteService->sqlExisteInformePendiente('pasantes');
        $reporteSql = $expedienteService->sqlExisteReporteEnviado('pasantes');

        $baseQuery = Pasante::query()
            ->join('asignaciones_supervision as asig', function ($join): void {
                $join->on('asig.pasante_id', '=', 'pasantes.id')
                    ->where('asig.estado', '=', 'activa');
            })
            ->leftJoin('users as u', 'u.id', '=', 'pasantes.user_id')
            ->leftJoin('estudiantes as e', 'e.id', '=', 'pasantes.estudiante_id')
            ->leftJoin('empresas as emp', 'emp.id', '=', 'pasantes.empresa_id')
            ->leftJoin('areas_pasantia as ap', 'ap.id', '=', 'pasantes.area_id')
            ->leftJoin('users as sup', 'sup.id', '=', 'asig.supervisor_id');

        if (! $esVicedecano) {
            $baseQuery->where('asig.supervisor_id', '=', $authUserId);
        }

        $totalAsignadosQuery = DB::table('asignaciones_supervision as asig')
            ->where('asig.estado', '=', 'activa');
        if (! $esVicedecano) {
            $totalAsignadosQuery->where('asig.supervisor_id', '=', $authUserId);
        }
        $totalAsignados = (int) $totalAsignadosQuery->count();

        $query = clone $baseQuery;

        if ($supervisorFiltroId !== null) {
            $query->where('asig.supervisor_id', '=', $supervisorFiltroId);
        }

        if ($search !== '') {
            $escapado = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
            $like = '%'.mb_strtolower($escapado, 'UTF-8').'%';

            $query->whereRaw("pasantes.id IN (
                SELECT p1.id
                FROM pasantes p1
                INNER JOIN users u1 ON u1.id = p1.user_id
                WHERE LOWER(COALESCE(u1.nombres, '')) LIKE ? ESCAPE '!'
                   OR LOWER(COALESCE(u1.apellidos, '')) LIKE ? ESCAPE '!'
                   OR LOWER(TRIM(COALESCE(u1.nombres, '') || ' ' || COALESCE(u1.apellidos, ''))) LIKE ? ESCAPE '!'
                   OR LOWER(COALESCE(u1.correo_institucional, '')) LIKE ? ESCAPE '!'
                UNION
                SELECT p2.id
                FROM pasantes p2
                INNER JOIN estudiantes e2 ON e2.id = p2.estudiante_id
                WHERE LOWER(COALESCE(e2.codigo_estudiante, '')) LIKE ? ESCAPE '!'
                   OR (
                       p2.user_id IS NULL
                       AND (
                           LOWER(COALESCE(e2.nombres, '')) LIKE ? ESCAPE '!'
                           OR LOWER(COALESCE(e2.apellidos, '')) LIKE ? ESCAPE '!'
                           OR LOWER(TRIM(COALESCE(e2.nombres, '') || ' ' || COALESCE(e2.apellidos, ''))) LIKE ? ESCAPE '!'
                           OR LOWER(COALESCE(e2.correo_secundario, '')) LIKE ? ESCAPE '!'
                       )
                   )
                UNION
                SELECT p3.id
                FROM pasantes p3
                INNER JOIN empresas emp3 ON emp3.id = p3.empresa_id
                WHERE LOWER(COALESCE(emp3.nombre, '')) LIKE ? ESCAPE '!'
                UNION
                SELECT p4.id
                FROM pasantes p4
                INNER JOIN asignaciones_supervision a4 ON a4.pasante_id = p4.id AND a4.estado = 'activa'
                INNER JOIN users sup4 ON sup4.id = a4.supervisor_id
                WHERE LOWER(TRIM(COALESCE(sup4.nombres, '') || ' ' || COALESCE(sup4.apellidos, ''))) LIKE ? ESCAPE '!'
                UNION
                SELECT p5.id
                FROM pasantes p5
                INNER JOIN areas_pasantia ap5 ON ap5.id = p5.area_id
                WHERE LOWER(COALESCE(ap5.nombre, '')) LIKE ? ESCAPE '!'
                UNION
                SELECT p6.id
                FROM pasantes p6
                WHERE p6.area_id IS NULL
                  AND LOWER(COALESCE(p6.area_otro, '')) LIKE ? ESCAPE '!'
            )", array_fill(0, 13, $like));
        }

        if ($areaFiltro !== null) {
            $expedienteService->aplicarFiltroAreaSql($query, $areaFiltro, 'pasantes');
        }

        if ($faseFiltro !== null) {
            $expedienteService->aplicarFiltroFaseSql($query, $faseFiltro['codigo'], 'pasantes');
        }

        $withRelations = [
            'user:id,nombres,apellidos,correo_institucional',
            'user.fotoPerfil:id,user_id,hash,updated_at',
            'estudiante:id,codigo_estudiante,nombres,apellidos,correo_secundario,carrera,condicion',
            'empresa:id,nombre',
            'areaPasantia:id,codigo,nombre',
            'curriculumVitae:id,usuario_id,foto_url,updated_at',
            'asignacionActiva:id,pasante_id,supervisor_id,fecha_asignacion',
            'asignacionActiva.supervisor:id,nombres,apellidos',
        ];

        $offset = ($page - 1) * $perPage;

        $items = (clone $query)
            ->select([
                'pasantes.id',
                'pasantes.user_id',
                'pasantes.estudiante_id',
                'pasantes.supervisor_id',
                'pasantes.empresa_id',
                'pasantes.encargado_nombre',
                'pasantes.area_id',
                'pasantes.area_otro',
                'pasantes.fecha_inicio_pasantia',
                'pasantes.estado',
                'pasantes.updated_at',
            ])
            ->selectRaw("(CASE WHEN {$informeSql} THEN 1 ELSE 0 END) AS tiene_informe_pendiente")
            ->selectRaw("(CASE WHEN {$reporteSql} THEN 1 ELSE 0 END) AS tiene_reporte_enviado")
            ->selectRaw('COUNT(*) OVER() AS total_filtrado_win')
            ->orderByRaw("LOWER(TRIM(COALESCE(u.nombres, e.nombres, '') || ' ' || COALESCE(u.apellidos, e.apellidos, ''))) ASC")
            ->orderBy('pasantes.id', 'ASC')
            ->offset($offset)
            ->limit($perPage)
            ->with($withRelations)
            ->get();

        if ($items->isNotEmpty()) {
            $totalFiltrado = (int) $items->first()->getAttribute('total_filtrado_win');
        } else {
            $totalFiltrado = $page > 1 ? (int) (clone $query)->count('pasantes.id') : 0;
        }
        $ultimaPagina = max(1, (int) ceil($totalFiltrado / $perPage));

        $data = $items
            ->map(fn (Pasante $pasante) => $expedienteService->formatearItemLista($pasante, $esVicedecano))
            ->values()
            ->all();

        $meta = [
            'total_asignados' => $totalAsignados,
            'total_filtrado' => $totalFiltrado,
            'pagina' => $page,
            'por_pagina' => $perPage,
            'ultima_pagina' => $ultimaPagina,
        ];

        $payload = [
            'exito' => true,
            'data' => $data,
            'meta' => $meta,
        ];

        $response = response()->json($payload);
        $response->setEtag($etagHash);

        return $response;
    }

    /**
     * Expediente detallado de un estudiante asignado (y registro de acceso acotado a 1 cada 5 min).
     * GET /api/supervision/estudiantes/{pasanteId}
     */
    public function mostrarEstudiante(
        Request $request,
        $pasanteId,
        ExpedientePasanteService $expedienteService
    ): JsonResponse {
        if ($error = $this->verificarAccesoSupervision($request)) {
            return $error;
        }

        if (! is_numeric($pasanteId) || (int) $pasanteId <= 0) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Expediente no encontrado.',
            ], 404);
        }

        $authUserId = (int) $this->obtenerUsuarioIdJwt($request);
        $esVicedecano = $this->esRolVicedecano($request);

        $accesoLigero = $expedienteService->obtenerAccesoExpedienteLigero((int) $pasanteId);
        if (
            $accesoLigero === null
            || (! $esVicedecano && (int) ($accesoLigero->asig_supervisor_id ?? 0) !== $authUserId)
        ) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Expediente no encontrado.',
            ], 404);
        }

        // Comprobación ETag ligera antes de cargar las relaciones pesadas y registrar acceso (304 no registra acceso)
        $etagHash = $expedienteService->calcularEtagExpediente($accesoLigero);
        if ($res304 = $this->responderSiNoModificado($request, $etagHash)) {
            return $res304;
        }

        $pasante = Pasante::with([
            'user.fotoPerfil:id,user_id,hash,updated_at',
            'estudiante',
            'empresa:id,nombre',
            'areaPasantia:id,codigo,nombre',
            'curriculumVitae',
            'reportes' => fn ($q) => $q->orderBy('created_at')->orderBy('id'),
            'informesFinales' => fn ($q) => $q->orderBy('created_at')->orderBy('id'),
            'asignacionActiva.supervisor',
        ])->find((int) $pasanteId);

        if ($pasante === null || ! $this->puedeSupervisarPasante($request, $pasante)) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Expediente no encontrado.',
            ], 404);
        }

        $portafolios = Portafolio::where('usuario_id', $pasante->user_id)
            ->orderBy('id')
            ->get();

        $data = $expedienteService->formatearExpedienteCompleto($pasante, $portafolios);

        $payload = [
            'exito' => true,
            'data' => $data,
        ];

        $response = response()->json($payload);
        $response->setEtag($etagHash);

        $this->registrarAccesoExpediente($authUserId, (int) $pasante->id, $request);

        return $response;
    }

    /**
     * Sirve la fotografía binaria del pasante para su ficha/expediente.
     * Responde 404 unificado si no existe, no hay permiso o no tiene imagen válida.
     * GET /api/supervision/estudiantes/{pasanteId}/foto
     */
    public function fotoEstudiante(Request $request, $pasanteId): Response|JsonResponse
    {
        if ($error = $this->verificarAccesoSupervision($request)) {
            return $error;
        }

        $noEncontrada = fn () => response()->json([
            'exito' => false,
            'mensaje' => 'Fotografía no encontrada.',
        ], 404);

        if (! is_numeric($pasanteId) || (int) $pasanteId <= 0) {
            return $noEncontrada();
        }

        $pasante = Pasante::with([
            'user.fotoPerfil',
            'curriculumVitae:id,usuario_id,foto_url,updated_at',
        ])->find((int) $pasanteId);

        if ($pasante === null || ! $this->puedeSupervisarPasante($request, $pasante)) {
            return $noEncontrada();
        }

        $imagen = $this->extraerImagenBinariaPasante($pasante);
        if ($imagen === null) {
            return $noEncontrada();
        }

        $etag = '"'.$imagen['hash'].'"';
        $ifNoneMatch = trim((string) $request->header('If-None-Match', ''));
        if ($ifNoneMatch === $etag || trim($ifNoneMatch, '"') === $imagen['hash']) {
            return response('', 304, [
                'Cache-Control' => 'private, max-age=86400',
                'ETag' => $etag,
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return response($imagen['bytes'], 200, [
            'Content-Type' => $imagen['mime'],
            'Content-Length' => (string) strlen($imagen['bytes']),
            'Cache-Control' => 'private, max-age=86400',
            'ETag' => $etag,
            'X-Content-Type-Options' => 'nosniff',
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

        if (! $this->puedeSupervisarPasante($request, $reporte->pasante)) {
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

        if (! $this->puedeSupervisarPasante($request, $informe->pasante)) {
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

        if (! $this->puedeSupervisarPasante($request, $pasante)) {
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
     * Autocompletado de empresas para asignación (máximo 10, exclusivo para Vicedecano).
     * GET /api/supervision/empresas?search=
     */
    public function empresas(Request $request): JsonResponse
    {
        if ($error = $this->verificarAccesoVicedecano($request)) {
            return $error;
        }

        $validator = Validator::make($request->query(), [
            'search' => 'nullable|string|max:150',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'exito' => false,
                'mensaje' => $validator->errors()->first(),
            ], 422);
        }

        $search = trim((string) $request->query('search', ''));
        $query = Empresa::query()->select(['id', 'nombre'])->orderBy('nombre_normalizado');

        if ($search !== '') {
            $escapado = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], Empresa::normalizarNombre($search));
            $like = '%'.$escapado.'%';
            $query->whereRaw("nombre_normalizado LIKE ? ESCAPE '!'", [$like]);
        }

        return response()->json([
            'exito' => true,
            'data' => $query->limit(10)->get(),
        ]);
    }

    /**
     * Lista paginada (máx. 20/página) de usuarios activos con rol estudiante/pasante,
     * tengan o no ficha pasante, con búsqueda y filtro 100% en SQL (solo Vicedecano).
     * GET /api/supervision/pasantes-asignacion
     */
    public function pasantesParaAsignacion(Request $request, ExpedientePasanteService $expedienteService): JsonResponse
    {
        if ($error = $this->verificarAccesoVicedecano($request)) {
            return $error;
        }

        $validador = Validator::make($request->query(), [
            'search' => 'nullable|string|max:120',
            'filtro' => 'nullable|string|in:todos,sin_asignar,asignados',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:20',
        ], [
            'per_page.max' => 'El parámetro per_page no puede superar 20 registros.',
            'per_page.min' => 'El parámetro per_page debe ser al menos 1.',
            'filtro.in' => 'El filtro indicado no es válido (usa todos, sin_asignar o asignados).',
        ]);

        if ($validador->fails()) {
            return response()->json([
                'exito' => false,
                'mensaje' => $validador->errors()->first(),
                'errores' => $validador->errors(),
            ], 422);
        }

        $filtro = strtolower(trim((string) $request->query('filtro', 'todos')));
        $search = trim((string) $request->query('search', ''));
        $perPage = (int) ($request->query('per_page') ?: 15);
        $page = max(1, (int) ($request->query('page') ?: 1));

        $etagHash = $expedienteService->calcularEtagPasantesAsignacion([
            'search' => $search,
            'filtro' => $filtro,
            'page' => $page,
            'per_page' => $perPage,
        ]);

        if ($res304 = $this->responderSiNoModificado($request, $etagHash)) {
            return $res304;
        }

        $baseQuery = User::query()
            ->whereRaw("LOWER(TRIM(COALESCE(users.rol, ''))) IN ('estudiante', 'pasante')")
            ->whereRaw("LOWER(TRIM(COALESCE(users.estado, ''))) = 'activo'")
            ->leftJoin('pasantes as p', 'p.user_id', '=', 'users.id')
            ->leftJoin('asignaciones_supervision as asig', function ($join): void {
                $join->on('asig.pasante_id', '=', 'p.id')
                    ->where('asig.estado', '=', 'activa');
            });

        $totalGeneral = (int) DB::table('users')
            ->whereRaw("LOWER(TRIM(COALESCE(rol, ''))) IN ('estudiante', 'pasante')")
            ->whereRaw("LOWER(TRIM(COALESCE(estado, ''))) = 'activo'")
            ->count();
        $totalAsignados = (int) DB::table('users')
            ->join('pasantes as p', 'p.user_id', '=', 'users.id')
            ->join('asignaciones_supervision as asig', function ($join): void {
                $join->on('asig.pasante_id', '=', 'p.id')
                    ->where('asig.estado', '=', 'activa');
            })
            ->whereRaw("LOWER(TRIM(COALESCE(users.rol, ''))) IN ('estudiante', 'pasante')")
            ->whereRaw("LOWER(TRIM(COALESCE(users.estado, ''))) = 'activo'")
            ->count('users.id');
        $totalSinAsignar = max(0, $totalGeneral - $totalAsignados);

        $query = clone $baseQuery;

        if ($filtro === 'sin_asignar') {
            $query->whereNull('asig.id');
        } elseif ($filtro === 'asignados') {
            $query->whereNotNull('asig.id');
        }

        if ($search !== '') {
            $escapado = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search);
            $like = '%'.mb_strtolower($escapado, 'UTF-8').'%';

            $query->whereRaw("users.id IN (
                SELECT u2.id
                FROM users u2
                WHERE LOWER(TRIM(COALESCE(u2.rol, ''))) IN ('estudiante', 'pasante')
                  AND LOWER(TRIM(COALESCE(u2.estado, ''))) = 'activo'
                  AND (
                      LOWER(COALESCE(u2.nombres, '')) LIKE ? ESCAPE '!'
                      OR LOWER(COALESCE(u2.apellidos, '')) LIKE ? ESCAPE '!'
                      OR LOWER(TRIM(COALESCE(u2.nombres, '') || ' ' || COALESCE(u2.apellidos, ''))) LIKE ? ESCAPE '!'
                      OR LOWER(COALESCE(u2.correo_institucional, '')) LIKE ? ESCAPE '!'
                  )
                UNION
                SELECT p2.user_id
                FROM pasantes p2
                INNER JOIN estudiantes e2 ON e2.id = p2.estudiante_id
                WHERE p2.user_id IS NOT NULL
                  AND (
                      LOWER(COALESCE(e2.codigo_estudiante, '')) LIKE ? ESCAPE '!'
                      OR LOWER(COALESCE(e2.carrera, '')) LIKE ? ESCAPE '!'
                  )
                UNION
                SELECT u3.id
                FROM users u3
                INNER JOIN estudiantes e3
                    ON LOWER(TRIM(COALESCE(e3.correo_secundario, ''))) = LOWER(TRIM(COALESCE(u3.correo_institucional, '')))
                LEFT JOIN pasantes p3 ON p3.user_id = u3.id
                WHERE p3.estudiante_id IS NULL
                  AND (
                      LOWER(COALESCE(e3.codigo_estudiante, '')) LIKE ? ESCAPE '!'
                      OR LOWER(COALESCE(e3.carrera, '')) LIKE ? ESCAPE '!'
                  )
                UNION
                SELECT p4.user_id
                FROM pasantes p4
                INNER JOIN empresas emp4 ON emp4.id = p4.empresa_id
                WHERE p4.user_id IS NOT NULL
                  AND LOWER(COALESCE(emp4.nombre, '')) LIKE ? ESCAPE '!'
                UNION
                SELECT p5.user_id
                FROM pasantes p5
                INNER JOIN asignaciones_supervision a5 ON a5.pasante_id = p5.id AND a5.estado = 'activa'
                INNER JOIN users sup5 ON sup5.id = a5.supervisor_id
                WHERE p5.user_id IS NOT NULL
                  AND LOWER(TRIM(COALESCE(sup5.nombres, '') || ' ' || COALESCE(sup5.apellidos, ''))) LIKE ? ESCAPE '!'
                UNION
                SELECT p6.user_id
                FROM pasantes p6
                INNER JOIN areas_pasantia ap6 ON ap6.id = p6.area_id
                WHERE p6.user_id IS NOT NULL
                  AND LOWER(COALESCE(ap6.nombre, '')) LIKE ? ESCAPE '!'
                UNION
                SELECT p7.user_id
                FROM pasantes p7
                WHERE p7.user_id IS NOT NULL
                  AND p7.area_id IS NULL
                  AND LOWER(COALESCE(p7.area_otro, '')) LIKE ? ESCAPE '!'
            )", array_fill(0, 12, $like));
        }

        $perPage = (int) ($request->query('per_page') ?: 15);
        $page = max(1, (int) ($request->query('page') ?: 1));
        $offset = ($page - 1) * $perPage;

        $filas = (clone $query)
            ->select('users.*')
            ->selectRaw('COUNT(*) OVER() AS total_filtrado_win')
            ->orderByRaw('CASE WHEN asig.id IS NULL THEN 0 ELSE 1 END ASC')
            ->orderByRaw("LOWER(TRIM(COALESCE(users.nombres, '') || ' ' || COALESCE(users.apellidos, ''))) ASC")
            ->orderBy('users.id', 'ASC')
            ->offset($offset)
            ->limit($perPage)
            ->with([
                'estudiante',
                'fotoPerfil:id,user_id,hash,updated_at',
                'curriculumVitae:id,usuario_id,updated_at',
                'pasante.estudiante',
                'pasante.empresa:id,nombre',
                'pasante.areaPasantia:id,codigo,nombre',
                'pasante.asignacionActiva.supervisor:id,nombres,apellidos',
            ])
            ->get();

        if ($filas->isNotEmpty()) {
            $totalFiltrado = (int) $filas->first()->getAttribute('total_filtrado_win');
        } else {
            $totalFiltrado = $page > 1 ? (int) (clone $query)->count('users.id') : 0;
        }
        $ultimaPagina = max(1, (int) ceil($totalFiltrado / $perPage));

        $datos = $filas->map(function (User $usuario) use ($expedienteService): array {
            $pasante = $usuario->pasante;
            $est = $pasante?->estudiante ?? $usuario->estudiante;
            $nombreCompleto = trim(($usuario->nombres ?? '').' '.($usuario->apellidos ?? ''));
            $asignacionActiva = $pasante?->asignacionActiva;
            $sup = $asignacionActiva?->supervisor;
            $supNombre = $sup ? trim("{$sup->nombres} {$sup->apellidos}") : null;

            return [
                'pasante_id' => $pasante ? (int) $pasante->id : null,
                'user_id' => (int) $usuario->id,
                'tiene_ficha_pasante' => $pasante !== null,
                'nombre_completo' => $nombreCompleto !== '' ? $nombreCompleto : 'Estudiante #'.$usuario->id,
                'codigo_estudiante' => $est?->codigo_estudiante,
                'correo' => $usuario->correo_institucional ?? $est?->correo_secundario,
                'carrera' => $est?->carrera,
                'foto_url' => $pasante
                    ? $expedienteService->resolverFotoVersionadaUrl($pasante, $usuario->fotoPerfil, $usuario->curriculumVitae)
                    : $usuario->fotoPerfil?->urlVersionada(),
                'area' => $pasante ? $expedienteService->calcularArea($pasante) : ExpedientePasanteService::SIN_DATO,
                'area_id' => $pasante?->area_id ? (int) $pasante->area_id : null,
                'area_otro' => $pasante?->area_otro,
                'empresa_id' => $pasante?->empresa_id ? (int) $pasante->empresa_id : null,
                'empresa' => $pasante?->empresa?->nombre,
                'encargado_nombre' => $pasante?->encargado_nombre,
                'fecha_inicio' => $pasante ? $expedienteService->calcularFechaInicio($pasante) : null,
                'supervisor_id' => $asignacionActiva?->supervisor_id ? (int) $asignacionActiva->supervisor_id : null,
                'supervisor_nombre' => $supNombre !== '' ? $supNombre : null,
            ];
        })->values()->all();

        $response = response()->json([
            'exito' => true,
            'data' => $datos,
            'meta' => [
                'total' => $totalFiltrado,
                'pagina' => $page,
                'por_pagina' => $perPage,
                'ultima_pagina' => $ultimaPagina,
                'total_general' => $totalGeneral,
                'total_sin_asignar' => $totalSinAsignar,
                'total_asignados' => $totalAsignados,
            ],
        ]);
        $response->setEtag($etagHash);

        return $response;
    }

    /**
     * Asigna uno o varios pasantes a un supervisor activo con área, empresa y fecha de inicio.
     * Crea la ficha en pasantes dentro de la misma transacción si aún no existe.
     * POST /api/supervision/asignar
     */
    public function asignar(Request $request, ExpedientePasanteService $expedienteService): JsonResponse
    {
        if ($error = $this->verificarAccesoVicedecano($request)) {
            return $error;
        }

        $maxFecha = now()->addYear()->toDateString();

        $validator = Validator::make($request->all(), [
            'supervisor_id' => 'required|integer|exists:users,id',
            'user_id' => 'nullable|integer|exists:users,id',
            'pasante_id' => 'nullable|integer|exists:pasantes,id',
            'pasante_ids' => 'nullable|array|min:1',
            'pasante_ids.*' => 'integer|exists:pasantes,id',
            'area_id' => 'nullable|integer|exists:areas_pasantia,id',
            'area_otro' => 'nullable|string|max:100',
            'empresa' => 'required|string|max:150',
            'fecha_inicio' => "required|date|after_or_equal:2000-01-01|before_or_equal:{$maxFecha}",
            'observaciones' => 'nullable|string|max:500',
        ], [
            'fecha_inicio.after_or_equal' => 'La fecha de inicio debe ser igual o posterior al 2000-01-01.',
            'fecha_inicio.before_or_equal' => "La fecha de inicio no puede exceder el {$maxFecha}.",
        ]);

        if ($validator->fails()) {
            return response()->json([
                'exito' => false,
                'mensaje' => $validator->errors()->first() ?: 'Datos inválidos para la asignación.',
                'errores' => $validator->errors(),
            ], 422);
        }

        $areaResuelta = $this->validarYResolverAreaAsignacion(
            $request->filled('area_id') ? (int) $request->input('area_id') : null,
            $request->input('area_otro')
        );
        if (isset($areaResuelta['error'])) {
            return response()->json(['exito' => false, 'mensaje' => $areaResuelta['error']], 422);
        }

        $empresaLimpia = trim((string) preg_replace('/\s+/', ' ', (string) $request->input('empresa', '')));
        if ($empresaLimpia === '' || mb_strlen($empresaLimpia, 'UTF-8') > 150) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'El nombre de la empresa es obligatorio y no puede superar los 150 caracteres.',
            ], 422);
        }

        $encargadoResuelto = $this->validarEncargadoNombre($request->input('encargado_nombre'));
        if (isset($encargadoResuelto['error'])) {
            return response()->json([
                'exito' => false,
                'mensaje' => $encargadoResuelto['error'],
                'errores' => ['encargado_nombre' => [$encargadoResuelto['error']]],
            ], 422);
        }
        $encargadoNombre = $encargadoResuelto['valor'];

        $fechaInicio = Carbon::parse((string) $request->input('fecha_inicio'))->format('Y-m-d');

        $supervisorUser = User::with('personalAdministrativo')->find((int) $request->input('supervisor_id'));
        if (! $this->esSupervisorActivoValido($supervisorUser)) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'El usuario seleccionado no corresponde a un supervisor activo.',
            ], 422);
        }

        $objetivos = $this->resolverUsuariosDestinoAsignacion($request);
        if (isset($objetivos['error'])) {
            return response()->json(['exito' => false, 'mensaje' => $objetivos['error']], 422);
        }

        $authUserId = (int) $this->obtenerUsuarioIdJwt($request);
        $facultad = $supervisorUser->personalAdministrativo?->facultad;
        $observaciones = $request->filled('observaciones') ? trim((string) $request->input('observaciones')) : null;
        $supervisorNombre = trim("{$supervisorUser->nombres} {$supervisorUser->apellidos}");
        $userIds = $objetivos['user_ids'];
        $ip = $request->ip();

        $resultado = DB::transaction(function () use (
            $userIds,
            $supervisorUser,
            $authUserId,
            $facultad,
            $observaciones,
            $areaResuelta,
            $empresaLimpia,
            $encargadoNombre,
            $fechaInicio,
            $ip
        ) {
            $empresa = $this->resolverOCrearEmpresa($empresaLimpia);

            $usuarios = User::with(['estudiante', 'curriculumVitae:id,usuario_id'])
                ->whereIn('id', $userIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $pasantesExistentes = Pasante::whereIn('user_id', $userIds)
                ->lockForUpdate()
                ->get()
                ->keyBy('user_id');

            $creadas = [];
            $pasantes = [];
            $reasignaciones = [];

            foreach ($userIds as $userId) {
                /** @var User $usuario */
                $usuario = $usuarios->get($userId);
                $pasante = $pasantesExistentes->get($userId);
                $encargadoAnterior = $pasante?->encargado_nombre;

                if ($pasante === null) {
                    $tieneCv = $usuario->curriculumVitae !== null;
                    $pasante = Pasante::create([
                        'user_id' => $usuario->id,
                        'estudiante_id' => $usuario->estudiante?->id,
                        'supervisor_id' => $supervisorUser->id,
                        'empresa_id' => $empresa->id,
                        'encargado_nombre' => $encargadoNombre,
                        'area_id' => $areaResuelta['area_id'],
                        'area_otro' => $areaResuelta['area_otro'],
                        'fecha_inicio_pasantia' => $fechaInicio,
                        'area' => $usuario->estudiante?->carrera ?? 'Sin dato',
                        'tipo_pasantia' => 'interna',
                        'estado' => 'en_proceso',
                        'fase_actual' => $tieneCv ? 'Fase 2' : 'Fase 1',
                        'fase1_curriculum' => $tieneCv ? 'completado' : 'pendiente',
                        'fase2_aceptado' => 'pendiente',
                        'fase3_practicas' => 'pendiente',
                        'fase4_informe_final' => 'pendiente',
                        'horas_aprobadas' => 0,
                    ]);
                } else {
                    $pasante->update([
                        'supervisor_id' => $supervisorUser->id,
                        'empresa_id' => $empresa->id,
                        'encargado_nombre' => $encargadoNombre,
                        'area_id' => $areaResuelta['area_id'],
                        'area_otro' => $areaResuelta['area_otro'],
                        'fecha_inicio_pasantia' => $fechaInicio,
                    ]);
                }

                $this->auditarCambioEncargado($authUserId, $pasante, $encargadoAnterior, $encargadoNombre, $ip);

                $pasante->setRelation('user', $usuario);
                if ($usuario->relationLoaded('estudiante')) {
                    $pasante->setRelation('estudiante', $usuario->estudiante);
                }

                $supervisoresPrevios = AsignacionSupervision::where('pasante_id', $pasante->id)
                    ->where('estado', 'activa')
                    ->pluck('supervisor_id')
                    ->map(fn ($id) => (int) $id)
                    ->filter(fn ($id) => $id > 0 && $id !== (int) $supervisorUser->id)
                    ->unique()
                    ->values()
                    ->all();

                AsignacionSupervision::where('pasante_id', $pasante->id)
                    ->where('estado', 'activa')
                    ->update(['estado' => 'reasignada']);

                $asignacion = AsignacionSupervision::create([
                    'pasante_id' => $pasante->id,
                    'supervisor_id' => $supervisorUser->id,
                    'asignado_por_id' => $authUserId,
                    'facultad' => $facultad,
                    'estado' => 'activa',
                    'observaciones' => $observaciones,
                    'fecha_asignacion' => now(),
                ]);

                $pasanteActualizado = $pasante->fresh(['user', 'estudiante', 'empresa', 'areaPasantia']);
                $creadas[] = $asignacion;
                $pasantes[] = $pasanteActualizado;
                if (! empty($supervisoresPrevios)) {
                    $reasignaciones[] = [
                        'pasante' => $pasanteActualizado,
                        'supervisores_previos' => $supervisoresPrevios,
                    ];
                }
            }

            return [
                'creadas' => $creadas,
                'pasantes' => $pasantes,
                'reasignaciones' => $reasignaciones,
                'empresa' => $empresa,
            ];
        });

        $this->notificarAsignaciones(
            $resultado['pasantes'],
            $supervisorUser,
            $supervisorNombre,
            $authUserId,
            $areaResuelta['etiqueta'],
            $resultado['empresa']->nombre,
            $fechaInicio
        );
        $this->notificarCambioSupervisorAnterior(
            $resultado['reasignaciones'],
            $supervisorNombre,
            $authUserId
        );

        return response()->json([
            'exito' => true,
            'mensaje' => count($resultado['creadas']) === 1
                ? "Pasante asignado correctamente a {$supervisorNombre}."
                : count($resultado['creadas'])." pasantes asignados correctamente a {$supervisorNombre}.",
            'total_asignados' => count($resultado['creadas']),
            'supervisor_id' => $supervisorUser->id,
            'data' => [
                'pasante_id' => $resultado['pasantes'][0]->id ?? null,
                'area' => $expedienteService->calcularArea($resultado['pasantes'][0]),
                'empresa' => $resultado['empresa']->nombre,
                'encargado_nombre' => $encargadoNombre,
                'fecha_inicio' => $fechaInicio,
            ],
        ]);
    }

    /**
     * Permite al Vicedecano corregir área, empresa, encargado en la empresa o fecha de inicio
     * sin reasignar supervisor. El cambio de encargado queda auditado.
     * PATCH /api/supervision/asignaciones/{pasanteId}
     */
    public function actualizarAsignacion(
        Request $request,
        $pasanteId,
        ExpedientePasanteService $expedienteService
    ): JsonResponse {
        if ($error = $this->verificarAccesoVicedecano($request)) {
            return $error;
        }

        $pasante = Pasante::with(['user', 'estudiante', 'empresa', 'areaPasantia', 'asignacionActiva.supervisor'])
            ->find($pasanteId);

        if ($pasante === null) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Pasante no encontrado.',
            ], 404);
        }

        $input = $request->all();
        $tocaArea = array_key_exists('area_id', $input) || array_key_exists('area_otro', $input);
        $tocaEmpresa = array_key_exists('empresa', $input);
        $tocaFecha = array_key_exists('fecha_inicio', $input);
        $tocaEncargado = array_key_exists('encargado_nombre', $input);

        if (! $tocaArea && ! $tocaEmpresa && ! $tocaFecha && ! $tocaEncargado) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Debes enviar al menos un campo para corregir (área, empresa, encargado o fecha de inicio).',
            ], 422);
        }

        $maxFecha = now()->addYear()->toDateString();
        $rules = [];
        if ($tocaArea) {
            $rules['area_id'] = 'nullable|integer|exists:areas_pasantia,id';
            $rules['area_otro'] = 'nullable|string|max:100';
        }
        if ($tocaEmpresa) {
            $rules['empresa'] = 'required|string|max:150';
        }
        if ($tocaFecha) {
            $rules['fecha_inicio'] = "required|date|after_or_equal:2000-01-01|before_or_equal:{$maxFecha}";
        }

        $validator = Validator::make($input, $rules, [
            'fecha_inicio.after_or_equal' => 'La fecha de inicio debe ser igual o posterior al 2000-01-01.',
            'fecha_inicio.before_or_equal' => "La fecha de inicio no puede exceder el {$maxFecha}.",
        ]);

        if ($validator->fails()) {
            return response()->json([
                'exito' => false,
                'mensaje' => $validator->errors()->first() ?: 'Datos inválidos al corregir la asignación.',
                'errores' => $validator->errors(),
            ], 422);
        }

        $cambios = [];

        if ($tocaArea) {
            $areaResuelta = $this->validarYResolverAreaAsignacion(
                $request->filled('area_id') ? (int) $request->input('area_id') : null,
                $request->input('area_otro')
            );
            if (isset($areaResuelta['error'])) {
                return response()->json(['exito' => false, 'mensaje' => $areaResuelta['error']], 422);
            }
            $cambios['area_id'] = $areaResuelta['area_id'];
            $cambios['area_otro'] = $areaResuelta['area_otro'];
        }

        if ($tocaEmpresa) {
            $empresaLimpia = trim((string) preg_replace('/\s+/', ' ', (string) $request->input('empresa', '')));
            if ($empresaLimpia === '' || mb_strlen($empresaLimpia, 'UTF-8') > 150) {
                return response()->json([
                    'exito' => false,
                    'mensaje' => 'El nombre de la empresa es obligatorio y no puede superar los 150 caracteres.',
                ], 422);
            }
        } else {
            $empresaLimpia = null;
        }

        $encargadoNombre = null;
        if ($tocaEncargado) {
            $encargadoResuelto = $this->validarEncargadoNombre($input['encargado_nombre']);
            if (isset($encargadoResuelto['error'])) {
                return response()->json([
                    'exito' => false,
                    'mensaje' => $encargadoResuelto['error'],
                    'errores' => ['encargado_nombre' => [$encargadoResuelto['error']]],
                ], 422);
            }
            $encargadoNombre = $encargadoResuelto['valor'];
            $cambios['encargado_nombre'] = $encargadoNombre;
        }

        if ($tocaFecha) {
            $cambios['fecha_inicio_pasantia'] = Carbon::parse((string) $request->input('fecha_inicio'))->format('Y-m-d');
        }

        $authUserId = (int) $this->obtenerUsuarioIdJwt($request);
        $ip = $request->ip();

        $pasanteActualizado = DB::transaction(function () use ($pasante, $cambios, $empresaLimpia, $encargadoNombre, $authUserId, $ip) {
            $locked = Pasante::where('id', $pasante->id)->lockForUpdate()->firstOrFail();
            $encargadoAnterior = $locked->encargado_nombre;

            if ($empresaLimpia !== null) {
                $empresa = $this->resolverOCrearEmpresa($empresaLimpia);
                $cambios['empresa_id'] = $empresa->id;
            }

            $locked->update($cambios);

            if ($encargadoNombre !== null) {
                $this->auditarCambioEncargado($authUserId, $locked, $encargadoAnterior, $encargadoNombre, $ip);
            }

            return $locked->fresh(['user', 'estudiante', 'empresa', 'areaPasantia', 'asignacionActiva.supervisor']);
        });

        $sup = $pasanteActualizado->asignacionActiva?->supervisor;
        $supervisorNombre = $sup ? trim("{$sup->nombres} {$sup->apellidos}") : '';
        $encargadoActual = trim((string) ($pasanteActualizado->encargado_nombre ?? ''));

        return response()->json([
            'exito' => true,
            'mensaje' => 'Datos de la pasantía actualizados correctamente.',
            'data' => [
                'pasante_id' => (int) $pasanteActualizado->id,
                'area' => $expedienteService->calcularArea($pasanteActualizado),
                'empresa' => $pasanteActualizado->empresa?->nombre ?? ExpedientePasanteService::SIN_DATO,
                'fecha_inicio' => $expedienteService->calcularFechaInicio($pasanteActualizado),
                'supervisor_id' => $pasanteActualizado->supervisor_id ? (int) $pasanteActualizado->supervisor_id : null,
                'supervisor' => $supervisorNombre !== '' ? $supervisorNombre : ExpedientePasanteService::SIN_DATO,
                // Encargado en la empresa: null si no se ha registrado; nunca el supervisor.
                'encargado_nombre' => $encargadoActual !== '' ? $encargadoActual : null,
                'encargado' => $encargadoActual !== '' ? $encargadoActual : null,
            ],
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

        $pasante = Pasante::with(['user', 'estudiante'])->find($pasanteId);
        if ($pasante === null) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Pasante no encontrado.',
            ], 404);
        }

        $authUserId = (int) $this->obtenerUsuarioIdJwt($request);

        $supervisoresAfectados = DB::transaction(function () use ($pasante): array {
            $activos = AsignacionSupervision::where('pasante_id', $pasante->id)
                ->where('estado', 'activa')
                ->pluck('supervisor_id')
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0)
                ->unique()
                ->values()
                ->all();

            if (empty($activos) && $pasante->supervisor_id) {
                $activos = [(int) $pasante->supervisor_id];
            }

            AsignacionSupervision::where('pasante_id', $pasante->id)
                ->where('estado', 'activa')
                ->update(['estado' => 'finalizada']);

            $pasante->supervisor_id = null;
            $pasante->save();

            return $activos;
        });

        $this->notificarRetiroAsignacion($pasante, $supervisoresAfectados, $authUserId);

        return response()->json([
            'exito' => true,
            'mensaje' => 'Asignación de supervisión retirada correctamente.',
        ]);
    }

    // ─── Helpers privados ─────────────────────────────────────────

    private function responderSiNoModificado(Request $request, string $etagHash): ?JsonResponse
    {
        $probe = response()->json(null, 200);
        $probe->setEtag($etagHash);
        if ($probe->isNotModified($request)) {
            return $probe;
        }

        return null;
    }

    private function verificarAccesoSupervision(Request $request): ?JsonResponse
    {
        if ($this->obtenerUsuarioIdJwt($request) === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        if (! $this->esUsuarioPrivilegiado($request)) {
            return $this->respuestaNoAutorizado('Solo el personal autorizado de supervisión o administración puede acceder a este módulo.');
        }

        return null;
    }

    private function verificarAccesoVicedecano(Request $request): ?JsonResponse
    {
        if ($error = $this->verificarAccesoSupervision($request)) {
            return $error;
        }

        if (! $this->esRolVicedecano($request)) {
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

        if (! $esVicedecano) {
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
        $nombreUser = trim(($pasante->user?->nombres ?? '').' '.($pasante->user?->apellidos ?? ''));
        if ($nombreUser !== '') {
            return $nombreUser;
        }
        $nombreEst = trim(($pasante->estudiante?->nombres ?? '').' '.($pasante->estudiante?->apellidos ?? ''));

        return $nombreEst !== '' ? $nombreEst : 'Pasante #'.$pasante->id;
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

        if ($personal === null && $user !== null && ! empty($user->correo_institucional)) {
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
                'nombre_completo' => trim(($user?->nombres ?? $per->nombres).' '.($user?->apellidos ?? $per->apellidos)),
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

    /**
     * Valida exclusividad entre area_id del catálogo y area_otro personalizada.
     *
     * @return array{area_id?: ?int, area_otro?: ?string, etiqueta?: string, error?: string}
     */
    private function validarYResolverAreaAsignacion(?int $areaId, ?string $areaOtroInput): array
    {
        $areaOtroLimpia = trim((string) preg_replace('/\s+/', ' ', (string) $areaOtroInput));
        $areaOtro = $areaOtroLimpia !== '' ? $areaOtroLimpia : null;

        if ($areaId !== null && $areaOtro !== null) {
            return ['error' => 'Debes seleccionar un área del catálogo o escribir otra, pero no ambas.'];
        }

        if ($areaId === null && $areaOtro === null) {
            return ['error' => 'El área de pasantía es obligatoria.'];
        }

        if ($areaId !== null) {
            $area = AreaPasantia::where('id', $areaId)->where('activo', true)->first();
            if ($area === null) {
                return ['error' => 'El área de pasantía seleccionada no existe o está inactiva.'];
            }

            return [
                'area_id' => (int) $area->id,
                'area_otro' => null,
                'etiqueta' => (string) $area->nombre,
            ];
        }

        // Si el área escrita en "Otro" coincide con una del catálogo (ignorando mayúsculas y espacios),
        // se guarda como area_id del catálogo y no como area_otro.
        $areaOtroNorm = mb_strtolower((string) $areaOtro, 'UTF-8');
        $coincidenciaCatalogo = AreaPasantia::where('activo', true)
            ->get()
            ->first(function (AreaPasantia $area) use ($areaOtroNorm): bool {
                $nombreNorm = mb_strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $area->nombre)), 'UTF-8');
                $codigoNorm = mb_strtolower(trim((string) preg_replace('/\s+/', ' ', (string) $area->codigo)), 'UTF-8');

                return $areaOtroNorm === $nombreNorm || $areaOtroNorm === $codigoNorm;
            });

        if ($coincidenciaCatalogo !== null) {
            return [
                'area_id' => (int) $coincidenciaCatalogo->id,
                'area_otro' => null,
                'etiqueta' => (string) $coincidenciaCatalogo->nombre,
            ];
        }

        return [
            'area_id' => null,
            'area_otro' => $areaOtro,
            'etiqueta' => (string) $areaOtro,
        ];
    }

    private function registrarAccesoExpediente(int $authUserId, int $pasanteId, Request $request): void
    {
        $reciente = AccesoExpediente::where('user_id', $authUserId)
            ->where('pasante_id', $pasanteId)
            ->where('created_at', '>=', now()->subMinutes(5))
            ->exists();

        if ($reciente) {
            return;
        }

        AccesoExpediente::create([
            'user_id' => $authUserId,
            'pasante_id' => $pasanteId,
            'ip' => $request->ip(),
            'user_agent' => substr((string) ($request->userAgent() ?? ''), 0, 255) ?: null,
            'created_at' => now(),
        ]);
    }

    /**
     * Extrae los bytes y MIME seguro (JPG, PNG, WEBP) de la fotografía del pasante
     * desde fotos_perfil o, como respaldo heredado, desde curriculum_vitae.foto_url.
     *
     * @return array{bytes: string, mime: string, hash: string}|null
     */
    private function extraerImagenBinariaPasante(Pasante $pasante): ?array
    {
        $mimesPermitidos = ['image/jpeg', 'image/png', 'image/webp'];

        $fotoPerfil = $pasante->user?->fotoPerfil;
        if ($fotoPerfil !== null) {
            $bytes = $fotoPerfil->extraerContenidoBinario();
            if ($bytes !== '' && strlen($bytes) <= FotoPerfilController::MAX_BYTES) {
                $mime = strtolower(trim((string) $fotoPerfil->mime));
                $info = $this->leerInfoImagenSinWarnings($bytes);
                $mimeReal = is_array($info) ? strtolower((string) ($info['mime'] ?? '')) : '';
                if (in_array($mime, $mimesPermitidos, true) && in_array($mimeReal, $mimesPermitidos, true)) {
                    return [
                        'bytes' => $bytes,
                        'mime' => $mimeReal,
                        'hash' => $fotoPerfil->hash ?: hash('sha256', $bytes),
                    ];
                }
            }
        }

        $cvFoto = trim((string) ($pasante->curriculumVitae?->foto_url ?? ''));
        if ($cvFoto === '') {
            return null;
        }

        // 1. Respaldo en Data URI Base64 (solo JPEG/PNG/WEBP reales <= 2 MB)
        if (preg_match('/^data:(image\/(?:jpeg|jpg|png|webp));base64,([A-Za-z0-9+\/=\s]+)$/i', $cvFoto, $m)) {
            $b64 = preg_replace('/\s+/', '', $m[2]);
            if (! is_string($b64) || strlen($b64) > 2800000) {
                return null;
            }

            $bytes = base64_decode($b64, true);
            if (! is_string($bytes) || $bytes === '' || strlen($bytes) > FotoPerfilController::MAX_BYTES) {
                return null;
            }

            return $this->validarBytesImagenReal($bytes, $mimesPermitidos);
        }

        // 2. Ruta heredada (/api/storage/... o /storage/...): rechazar URLs externas, absolutas OS, ".." y symlinks
        $decodificada = rawurldecode($cvFoto);
        if (
            str_contains($decodificada, "\0")
            || str_contains($decodificada, '\\')
            || str_contains($decodificada, '..')
            || preg_match('#^(?:https?:)?//#i', $decodificada)
            || preg_match('/^[A-Za-z]:/', $decodificada)
        ) {
            return null;
        }

        if (! preg_match('#^/?(?:api/)?storage/(.+)$#i', $decodificada, $matchRuta)) {
            return null;
        }

        $rutaRelativa = ltrim(str_replace('\\', '/', $matchRuta[1]), '/');
        if (
            $rutaRelativa === ''
            || ! str_starts_with($rutaRelativa, 'cv_fotos/')
            || $this->contieneEnlaceSimbolicoEnAlmacenamiento($rutaRelativa)
        ) {
            return null;
        }

        $ext = strtolower(pathinfo($rutaRelativa, PATHINFO_EXTENSION));
        if (! in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            return null;
        }

        $resuelta = SafeFileResolver::resolveStorageFile($rutaRelativa);
        if ($resuelta === null || ! is_readable($resuelta) || is_link($resuelta)) {
            return null;
        }

        $bytes = file_get_contents($resuelta);
        if (! is_string($bytes) || $bytes === '' || strlen($bytes) > FotoPerfilController::MAX_BYTES) {
            return null;
        }

        return $this->validarBytesImagenReal($bytes, $mimesPermitidos);
    }

    /**
     * Comprueba que los bytes correspondan a una imagen real permitida (JPEG/PNG/WEBP).
     *
     * @param  list<string>  $mimesPermitidos
     * @return array{bytes: string, mime: string, hash: string}|null
     */
    private function validarBytesImagenReal(string $bytes, array $mimesPermitidos): ?array
    {
        $info = $this->leerInfoImagenSinWarnings($bytes);
        $mimeReal = is_array($info) ? strtolower((string) ($info['mime'] ?? '')) : '';
        if ($info === false || ! in_array($mimeReal, $mimesPermitidos, true)) {
            return null;
        }

        return [
            'bytes' => $bytes,
            'mime' => $mimeReal,
            'hash' => hash('sha256', $bytes),
        ];
    }

    /**
     * @return array<int|string, mixed>|false
     */
    private function leerInfoImagenSinWarnings(string $bytes): array|false
    {
        $prevHandler = set_error_handler(
            static fn (int $severity, string $message): bool => ($severity & error_reporting()) !== 0 || $message === ''
        );
        try {
            return getimagesizefromstring($bytes);
        } finally {
            if (restore_error_handler() === false && $prevHandler !== null) {
                Log::warning('No se pudo restaurar el manejador de errores previo en SupervisionController.');
            }
        }
    }

    private function contieneEnlaceSimbolicoEnAlmacenamiento(string $rutaRelativa): bool
    {
        $segmentos = explode('/', $rutaRelativa);

        foreach ([storage_path('app/public'), public_path('storage')] as $baseDir) {
            if (is_link($baseDir)) {
                return true;
            }

            $actual = $baseDir;
            foreach ($segmentos as $segmento) {
                $actual .= DIRECTORY_SEPARATOR.$segmento;
                if (is_link($actual)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Valida los identificadores recibidos (user_id, pasante_id o pasante_ids) y confirma
     * que cada usuario sea estudiante o pasante activo.
     *
     * @return array{user_ids?: list<int>, error?: string}
     */
    private function resolverUsuariosDestinoAsignacion(Request $request): array
    {
        $userIds = collect();

        if ($request->filled('user_id')) {
            $user = User::find((int) $request->input('user_id'));
            if (! $this->esUsuarioPasanteActivo($user)) {
                return ['error' => 'El usuario seleccionado debe tener rol de estudiante/pasante y estar activo.'];
            }
            $userIds->push((int) $user->id);
        }

        $pasanteIds = collect($request->input('pasante_ids', []));
        if ($request->filled('pasante_id')) {
            $pasanteIds->push((int) $request->input('pasante_id'));
        }
        $pasanteIds = $pasanteIds->map(fn ($id) => (int) $id)->filter(fn ($id) => $id > 0)->unique()->values();

        if ($pasanteIds->isNotEmpty()) {
            $pasantes = Pasante::with('user')->whereIn('id', $pasanteIds->all())->get();
            foreach ($pasantes as $pasante) {
                if (! $this->esUsuarioPasanteActivo($pasante->user)) {
                    return ['error' => 'Uno de los pasantes seleccionados no pertenece a un estudiante/pasante activo.'];
                }
                if ($request->filled('user_id') && (int) $request->input('user_id') !== (int) $pasante->user_id) {
                    return ['error' => 'El user_id y el pasante_id indicados no corresponden al mismo usuario.'];
                }
                $userIds->push((int) $pasante->user_id);
            }
        }

        $finales = $userIds->unique()->values()->all();
        if (empty($finales)) {
            return ['error' => 'Debes seleccionar al menos un estudiante o pasante para asignar.'];
        }

        return ['user_ids' => $finales];
    }

    private function esUsuarioPasanteActivo(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        $rol = strtolower(trim((string) $user->rol));
        $estado = strtolower(trim((string) $user->estado));

        return in_array($rol, ['estudiante', 'pasante'], true) && $estado === 'activo';
    }

    /**
     * Letras (con tildes, diéresis y ñ) separadas por un espacio, un guion, un punto o
     * un punto seguido de espacio ("Ing. Ana Ramírez", "Lic. José-Luis Pérez"); admite
     * un punto final ("Ana M."). Rechaza dígitos, apóstrofos, HTML y secuencias como
     * "..." o "--".
     */
    public const PATRON_ENCARGADO_NOMBRE = '/^[A-Za-zÁÉÍÓÚÜÑáéíóúüñ]+(?:(?:\. ?| |-)[A-Za-zÁÉÍÓÚÜÑáéíóúüñ]+)*\.?$/u';

    public const ENCARGADO_NOMBRE_MAX = 150;

    /**
     * Normaliza (trim y espacios colapsados) y valida el nombre del encargado en la empresa.
     *
     * @return array{valor: string}|array{error: string}
     */
    private function validarEncargadoNombre(mixed $valor): array
    {
        if ($valor !== null && ! is_string($valor)) {
            return ['error' => 'El encargado en la empresa debe ser un texto.'];
        }

        $limpio = trim((string) preg_replace('/\s+/u', ' ', (string) $valor));

        if ($limpio === '') {
            return ['error' => 'El encargado en la empresa es obligatorio.'];
        }

        if (mb_strlen($limpio, 'UTF-8') > self::ENCARGADO_NOMBRE_MAX) {
            return ['error' => 'El encargado en la empresa no puede superar los '.self::ENCARGADO_NOMBRE_MAX.' caracteres.'];
        }

        if (preg_match(self::PATRON_ENCARGADO_NOMBRE, $limpio) !== 1) {
            return ['error' => 'El encargado en la empresa solo admite letras, espacios, puntos y guiones.'];
        }

        return ['valor' => $limpio];
    }

    /**
     * Registra en auditoria_usuarios el cambio de encargado en la empresa. Usa un savepoint
     * propio: si la auditoría falla, se registra en el log y el cambio del pasante se
     * conserva (por ejemplo, un pasante sin cuenta todavía tiene user_id NULL).
     */
    private function auditarCambioEncargado(
        int $actorUserId,
        Pasante $pasante,
        ?string $anterior,
        string $nuevo,
        ?string $ip
    ): void {
        if ($anterior === $nuevo) {
            return;
        }

        try {
            DB::transaction(function () use ($actorUserId, $pasante, $anterior, $nuevo, $ip): void {
                AuditoriaUsuario::create([
                    'actor_user_id' => $actorUserId > 0 ? $actorUserId : null,
                    'objetivo_user_id' => $pasante->user_id ? (int) $pasante->user_id : null,
                    'objetivo_personal_id' => null,
                    'accion' => 'actualizar_encargado_empresa',
                    'valor_anterior' => [
                        'pasante_id' => (int) $pasante->id,
                        'encargado_nombre' => $anterior,
                    ],
                    'valor_nuevo' => [
                        'pasante_id' => (int) $pasante->id,
                        'encargado_nombre' => $nuevo,
                    ],
                    'ip' => $ip,
                    'created_at' => now(),
                ]);
            });
        } catch (\Throwable $e) {
            Log::warning('No se pudo auditar el cambio de encargado del pasante '.$pasante->id.': '.$e->getMessage());
        }
    }

    private function resolverOCrearEmpresa(string $nombre): Empresa
    {
        $nombreLimpio = trim((string) preg_replace('/\s+/', ' ', $nombre));
        $normalizado = Empresa::normalizarNombre($nombreLimpio);

        $existente = Empresa::where('nombre_normalizado', $normalizado)->lockForUpdate()->first();
        if ($existente !== null) {
            return $existente;
        }

        try {
            return Empresa::create([
                'nombre' => $nombreLimpio,
                'nombre_normalizado' => $normalizado,
            ]);
        } catch (QueryException $e) {
            $reintento = Empresa::where('nombre_normalizado', $normalizado)->first();
            if ($reintento !== null) {
                return $reintento;
            }
            throw $e;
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
        if ($personal === null) {
            return false;
        }

        if (strtolower(trim((string) $personal->estado)) !== 'activo') {
            return false;
        }

        return strtolower(trim((string) $personal->rol)) === 'supervisor';
    }

    private function notificarAsignaciones(
        $pasantes,
        User $supervisorUser,
        string $supervisorNombre,
        int $authUserId,
        string $areaEtiqueta,
        string $empresaNombre,
        string $fechaInicio
    ): void {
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
                        "{$supervisorNombre} ha sido asignado/a como tu supervisor de pasantías ({$areaEtiqueta} · {$empresaNombre} · inicio {$fechaInicio}).",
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
                    "Se te ha asignado la supervisión de {$nombrePasante}. Área: {$areaEtiqueta}. Empresa: {$empresaNombre}. Fecha de inicio: {$fechaInicio}.",
                    [
                        'tipo' => 'proceso_pasantia',
                        'origen_tipo' => 'usuario',
                        'remitente_id' => $authUserId,
                        'remitente_nombre' => $nombreVicedecano,
                        'enlace' => '/supervisor/estudiantes',
                    ]
                );
            } catch (\Throwable $e) {
                Log::warning('No se pudo emitir notificación de asignación: '.$e->getMessage());
            }
        }
    }

    /**
     * Notifica al supervisor anterior cuando un pasante es reasignado a otro supervisor.
     *
     * @param  list<array{pasante: Pasante, supervisores_previos: list<int>}>  $reasignaciones
     */
    private function notificarCambioSupervisorAnterior(
        array $reasignaciones,
        string $nuevoSupervisorNombre,
        int $authUserId
    ): void {
        if (empty($reasignaciones)) {
            return;
        }

        $remitente = User::find($authUserId);
        $nombreVicedecano = $remitente
            ? trim("{$remitente->nombres} {$remitente->apellidos}")
            : 'Vicedecanato';

        foreach ($reasignaciones as $item) {
            $nombrePasante = $this->nombreDesdePasante($item['pasante']);
            foreach ($item['supervisores_previos'] as $prevSupervisorId) {
                try {
                    Notificacion::crearNotificacion(
                        (int) $prevSupervisorId,
                        'Pasante reasignado',
                        "El seguimiento de {$nombrePasante} ha sido reasignado a {$nuevoSupervisorNombre}.",
                        [
                            'tipo' => 'proceso_pasantia',
                            'origen_tipo' => 'usuario',
                            'remitente_id' => $authUserId,
                            'remitente_nombre' => $nombreVicedecano,
                            'enlace' => '/supervisor/estudiantes',
                        ]
                    );
                } catch (\Throwable $e) {
                    Log::warning('No se pudo emitir notificación de reasignación al supervisor anterior: '.$e->getMessage());
                }
            }
        }
    }

    /**
     * Notifica al supervisor afectado (y al estudiante) cuando se retira una asignación activa.
     *
     * @param  list<int>  $supervisoresAfectados
     */
    private function notificarRetiroAsignacion(
        Pasante $pasante,
        array $supervisoresAfectados,
        int $authUserId
    ): void {
        $remitente = User::find($authUserId);
        $nombreVicedecano = $remitente
            ? trim("{$remitente->nombres} {$remitente->apellidos}")
            : 'Vicedecanato';
        $nombrePasante = $this->nombreDesdePasante($pasante);

        foreach ($supervisoresAfectados as $supervisorId) {
            try {
                Notificacion::crearNotificacion(
                    (int) $supervisorId,
                    'Asignación de pasante retirada',
                    "Se ha retirado tu asignación de supervisión sobre {$nombrePasante}.",
                    [
                        'tipo' => 'proceso_pasantia',
                        'origen_tipo' => 'usuario',
                        'remitente_id' => $authUserId,
                        'remitente_nombre' => $nombreVicedecano,
                        'enlace' => '/supervisor/estudiantes',
                    ]
                );
            } catch (\Throwable $e) {
                Log::warning('No se pudo emitir notificación de retiro de asignación al supervisor: '.$e->getMessage());
            }
        }

        if (! empty($supervisoresAfectados) && $pasante->user_id) {
            try {
                Notificacion::crearNotificacion(
                    (int) $pasante->user_id,
                    'Asignación de supervisión retirada',
                    'Se ha retirado temporalmente tu asignación de supervisión actual.',
                    [
                        'tipo' => 'proceso_pasantia',
                        'origen_tipo' => 'usuario',
                        'remitente_id' => $authUserId,
                        'remitente_nombre' => $nombreVicedecano,
                        'enlace' => '/pasante',
                    ]
                );
            } catch (\Throwable $e) {
                Log::warning('No se pudo emitir notificación de retiro de asignación al estudiante: '.$e->getMessage());
            }
        }
    }
}
