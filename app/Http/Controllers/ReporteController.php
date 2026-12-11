<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Models\Reporte;
use App\Models\ActividadReporte;
use App\Models\Pasante;
use App\Models\User;

class ReporteController extends Controller
{
    /**
     * Obtener datos iniciales para el formulario de nuevo reporte
     * (Nombre del pasante, área de pasantía y sugerencia de mes).
     * GET /api/reportes/formulario-inicial
     */
    public function formularioInicial(Request $request)
    {
        $userId = $this->obtenerUsuarioIdJwt($request);
        if ($userId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        $user = User::with('estudiante')->find($userId);
        $pasante = Pasante::where('user_id', $userId)->first();

        $nombreCompleto = $user ? trim("{$user->nombres} {$user->apellidos}") : '';
        $area = $pasante->area ?? ($user?->estudiante?->carrera ?? 'Ingeniería en Sistemas y Redes Informáticas');

        $meses = [
            1 => 'Enero', 2 => 'Febrero', 3 => 'Marzo', 4 => 'Abril',
            5 => 'Mayo', 6 => 'Junio', 7 => 'Julio', 8 => 'Agosto',
            9 => 'Septiembre', 10 => 'Octubre', 11 => 'Noviembre', 12 => 'Diciembre'
        ];
        $mesActual = $meses[(int)date('n')];

        return response()->json([
            'exito' => true,
            'data' => [
                'user_id' => $user?->id,
                'pasante_id' => $pasante?->id,
                'nombre_pasante' => $nombreCompleto,
                'area_pasantia' => $area,
                'mes_sugerido' => $mesActual,
            ]
        ]);
    }

    /**
     * Obtener la lista de reportes con filtros por búsqueda y estado.
     * GET /api/reportes
     */
    public function index(Request $request)
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        $esAdmin = $this->esAdminOVicedecano($request);
        $esSup = $this->esSupervisor($request);

        $userIdFiltro = $request->filled('user_id') ? (int) $request->query('user_id') : null;
        $pasanteIdFiltro = $request->filled('pasante_id') ? (int) $request->query('pasante_id') : null;

        if ($userIdFiltro !== null && !$this->puedeAccederARecurso($request, $userIdFiltro)) {
            return $this->respuestaNoAutorizado('No tienes permiso para consultar los reportes de otro usuario.');
        }

        if ($pasanteIdFiltro !== null) {
            $pasanteObjetivo = Pasante::find($pasanteIdFiltro);
            if ($pasanteObjetivo === null) {
                if (!$esAdmin) {
                    return $this->respuestaNoAutorizado('No tienes permiso para consultar los reportes de este pasante.');
                }
            } elseif (!$this->puedeAccederARecurso($request, (int) $pasanteObjetivo->user_id)) {
                return $this->respuestaNoAutorizado('No tienes permiso para consultar los reportes de este pasante.');
            }
        }

        $assignedUserIds = $esSup ? $this->obtenerUserIdsAsignadosASupervisor($authUserId) : [];

        if (!$esAdmin && $userIdFiltro === null && $pasanteIdFiltro === null) {
            if ($esSup && empty($assignedUserIds)) {
                return response()->json([
                    'exito' => true,
                    'data' => [],
                    'informes_finales' => [],
                ]);
            }
            if (!$esSup) {
                $userIdFiltro = $authUserId;
            }
        }

        $query = Reporte::with('actividades')
            ->withCount('actividades')
            ->orderByDesc('created_at');

        $informesQuery = \App\Models\InformeFinal::with(['reportes', 'presupuestoItems'])
            ->withCount('reportes')
            ->orderByDesc('created_at');

        if ($userIdFiltro !== null) {
            $query->where('user_id', $userIdFiltro);
            $informesQuery->where('user_id', $userIdFiltro);
        } elseif ($pasanteIdFiltro !== null) {
            $query->where('pasante_id', $pasanteIdFiltro);
            $informesQuery->where('pasante_id', $pasanteIdFiltro);
        } elseif ($esSup) {
            $query->whereIn('user_id', $assignedUserIds);
            $informesQuery->whereIn('user_id', $assignedUserIds);
        }

        // Filtro de búsqueda por mes, área, nombre del pasante u objetivo
        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($q) use ($search) {
                $q->where('mes', 'ilike', "%{$search}%")
                  ->orWhere('area_pasantia', 'ilike', "%{$search}%")
                  ->orWhere('nombre_pasante', 'ilike', "%{$search}%")
                  ->orWhere('objetivo', 'ilike', "%{$search}%");
            });
        }

        // Filtro por estado ('Enviado', 'En revisión', 'Aprobado', 'Observado')
        if ($request->filled('estado') && $request->query('estado') !== 'Todos') {
            $estadoFiltro = $request->query('estado');
            $query->where('estado', $estadoFiltro);
            $informesQuery->where('estado', $estadoFiltro);
        }

        $reportes = $query->get();
        $informesFinales = $informesQuery->get();

        return response()->json([
            'exito' => true,
            'data' => $reportes,
            'informes_finales' => $informesFinales,
        ]);
    }

    /**
     * Obtener un reporte específico por su ID.
     * GET /api/reportes/{id}
     */
    public function show(Request $request, $id)
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        $reporte = Reporte::with('actividades')
            ->withCount('actividades')
            ->find($id);

        if ($reporte === null) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Reporte no encontrado'
            ], 404);
        }

        if (!$this->puedeAccederARecurso($request, (int) $reporte->user_id)) {
            return $this->respuestaNoAutorizado('No tienes permiso para consultar este reporte.');
        }

        return response()->json([
            'exito' => true,
            'data' => $reporte
        ]);
    }

    /**
     * Crear un nuevo reporte mensual con sus actividades e imágenes.
     * POST /api/reportes
     */
    public function store(Request $request)
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        $this->normalizarDatosActividades($request);
        $validated = $this->validarDatosReporte($request, false);

        $esAdmin = $this->esAdminOVicedecano($request);
        if ($request->filled('user_id') && (int) $validated['user_id'] !== $authUserId && !$esAdmin) {
            return $this->respuestaNoAutorizado('No tienes permiso para crear un reporte a nombre de otro usuario.');
        }

        if ($request->filled('pasante_id') && !$esAdmin) {
            $pasanteObjetivo = Pasante::find((int) $validated['pasante_id']);
            if ($pasanteObjetivo === null || (int) $pasanteObjetivo->user_id !== $authUserId) {
                return $this->respuestaNoAutorizado('No tienes permiso para crear un reporte para otro pasante.');
            }
        }

        $userId = $esAdmin ? (int) ($validated['user_id'] ?? $authUserId) : $authUserId;

        $pasanteId = $esAdmin ? ($validated['pasante_id'] ?? null) : null;
        if (empty($pasanteId)) {
            $pasante = Pasante::where('user_id', $userId)->first();
            if ($pasante !== null) {
                $pasanteId = $pasante->id;
            }
        }

        $urlsEvidencias = $this->procesarEvidencias($request);

        $reporte = DB::transaction(function () use ($validated, $userId, $pasanteId, $urlsEvidencias) {
            $reporte = Reporte::create([
                'user_id' => $userId,
                'pasante_id' => $pasanteId,
                'area_pasantia' => $validated['area_pasantia'],
                'nombre_pasante' => $validated['nombre_pasante'],
                'mes' => $validated['mes'],
                'fecha_inicio' => $validated['fecha_inicio'],
                'fecha_fin' => $validated['fecha_fin'],
                'objetivo' => $validated['objetivo'],
                'estado' => $validated['estado'] ?? 'En revisión',
                'evidencias' => $urlsEvidencias,
            ]);

            $this->guardarActividades($reporte, $validated['actividades'] ?? []);

            return $reporte;
        });

        $this->registrarEventosNuevoReporte($reporte, (int)$userId, $validated, $urlsEvidencias);

        return response()->json([
            'exito' => true,
            'mensaje' => 'Reporte creado y enviado exitosamente.',
            'data' => $reporte->load('actividades')
        ], 201);
    }

    /**
     * Actualizar un reporte mensual existente.
     *
     * PUT /api/reportes/{id}
     */
    public function update(Request $request, $id)
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        $reporte = Reporte::find($id);

        if ($reporte === null) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Reporte no encontrado'
            ], 404);
        }

        if ((int) $reporte->user_id !== $authUserId) {
            return $this->respuestaNoAutorizado('No tienes permiso para actualizar este reporte.');
        }

        $this->normalizarDatosActividades($request);
        $validated = $this->validarDatosReporte($request, true);

        $conteoActividadesAntes = $reporte->actividades()->count();
        $conteoEvidenciasAntes = count($reporte->evidencias ?? []);
        $urlsEvidencias = $this->procesarEvidencias($request, $reporte->evidencias ?? []);

        DB::transaction(function () use ($reporte, $validated, $urlsEvidencias) {
            $reporte->update([
                'area_pasantia' => $validated['area_pasantia'],
                'nombre_pasante' => $validated['nombre_pasante'],
                'mes' => $validated['mes'],
                'fecha_inicio' => $validated['fecha_inicio'],
                'fecha_fin' => $validated['fecha_fin'],
                'objetivo' => $validated['objetivo'],
                'estado' => $validated['estado'] ?? $reporte->estado,
                'evidencias' => $urlsEvidencias,
            ]);

            if (isset($validated['actividades'])) {
                $reporte->actividades()->delete();
                $this->guardarActividades($reporte, $validated['actividades']);
            }
        });

        $userId = (int) ($reporte->user_id ?? $authUserId);
        $conteoActividadesDespues = isset($validated['actividades']) ? count($validated['actividades']) : $conteoActividadesAntes;
        $conteoEvidenciasDespues = count($urlsEvidencias);

        $this->registrarEventosActualizacionReporte(
            $reporte,
            $userId,
            [
                'mes' => $validated['mes'] ?? $reporte->mes,
                'actividades_antes' => $conteoActividadesAntes,
                'actividades_despues' => $conteoActividadesDespues,
                'evidencias_antes' => $conteoEvidenciasAntes,
                'evidencias_despues' => $conteoEvidenciasDespues,
            ]
        );

        return response()->json([
            'exito' => true,
            'mensaje' => 'Reporte actualizado exitosamente.',
            'data' => $reporte->load('actividades')
        ]);
    }

        /**
     * Eliminar un reporte mensual, sus actividades y evidencias.
     * DELETE /api/reportes/{id}
     */
    public function destroy(Request $request, $id)
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        $reporte = Reporte::find($id);

        if ($reporte === null) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Reporte no encontrado'
            ], 404);
        }

        if ((int) $reporte->user_id !== $authUserId) {
            return $this->respuestaNoAutorizado('No tienes permiso para eliminar este reporte.');
        }

        // Eliminar archivos físicos de evidencias si residen en storage local
        if (!empty($reporte->evidencias) && is_array($reporte->evidencias)) {
            foreach ($reporte->evidencias as $url) {
                if (is_string($url) && str_contains($url, '/reportes/evidencias/')) {
                    $path = $this->rutaRelativaDeAlmacenamiento($url);
                    Storage::disk('public')->delete($path);
                }
            }
        }

        $reporte->delete();

        return response()->json([
            'exito' => true,
            'mensaje' => 'Reporte eliminado correctamente.'
        ]);
    }

    /**
     * Cambiar el estado del reporte (ej. para revisión o aprobación de supervisores).
     * PATCH /api/reportes/{id}/estado
     */
    public function cambiarEstado(Request $request, $id)
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        if (!$this->esUsuarioPrivilegiado($request)) {
            return $this->respuestaNoAutorizado('Solo el personal autorizado puede cambiar el estado de un reporte.');
        }

        $request->validate([
            'estado' => 'required|string|in:Enviado,En revisión,Aprobado,Observado',
        ]);

        $reporte = Reporte::find($id);

        if ($reporte === null) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Reporte no encontrado'
            ], 404);
        }

        if (!$this->puedeSupervisarUsuario($request, (int) $reporte->user_id)) {
            return $this->respuestaNoAutorizado('No tienes permiso para cambiar el estado de un reporte de un pasante no asignado.');
        }

        $reporte->update(['estado' => $request->estado]);

        // Registrar cambio de estado o aprobación en el Historial de Progreso
        try {
            $estado = $request->estado;
            $categoria = match ($estado) {
                'Aprobado' => 'reportes_aprobados',
                'Observado' => 'reportes_rechazados',
                default => 'reportes',
            };
            $titulo = match ($estado) {
                'Aprobado' => 'Reporte aprobado',
                'Observado' => 'Observaciones en reporte',
                default => 'Cambio de estado de reporte',
            };
            $progresoCalculado = \App\Models\HistorialProgreso::calcularProgresoActual((int)$reporte->user_id, $estado === 'Aprobado');
            \App\Models\HistorialProgreso::registrar(
                (int) $reporte->user_id,
                $categoria,
                $titulo,
                [
                    'descripcion' => "Reporte del mes de {$reporte->mes} marcado como {$estado}",
                    'accion_texto' => 'Ver reporte',
                    'accion_url' => '/reportes/' . $reporte->id,
                    'progreso' => $progresoCalculado,
                ]
            );

            // Crear Notificación recibida para el pasante (ej. Observaciones o Aprobación)
            $esObservado = $estado === 'Observado';
            $remitenteNombre = $esObservado ? 'Jenny Flores' : 'Notificaciones';
            $origenTipo = $esObservado ? 'usuario' : 'sistema';
            $tituloNotif = $esObservado ? 'Observaciones' : ($estado === 'Aprobado' ? 'Reporte aprobado' : 'Proceso de pasantía');
            $mensajeNotif = $esObservado
                ? "Agregar 2 o 3 anexos más en el reporte del mes de {$reporte->mes}."
                : "El proceso de pasantía ha cambiado: tu reporte de {$reporte->mes} fue {$estado}.";

            \App\Models\Notificacion::crearNotificacion(
                (int) $reporte->user_id,
                $tituloNotif,
                $mensajeNotif,
                [
                    'tipo' => $esObservado ? 'observacion' : 'reporte',
                    'origen_tipo' => $origenTipo,
                    'remitente_nombre' => $remitenteNombre,
                    'enlace' => '/reportes/' . $reporte->id,
                ]
            );
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('No se pudo registrar historial o notificacion al cambiar estado: ' . $e->getMessage());
        }

        return response()->json([
            'exito' => true,
            'mensaje' => 'Estado del reporte actualizado correctamente.',
            'data' => $reporte
        ]);
    }

    /**
     * Normalizar campos alternativos de actividades para asegurar compatibilidad.
     */
    private function normalizarDatosActividades(Request $request): void
    {
        if ($request->has('actividades') && is_array($request->actividades)) {
            $actividades = $request->actividades;
            foreach ($actividades as $i => $act) {
                if (is_array($act)) {
                    // Mapear 'actividad_realizada' -> 'actividad' si viene con nombre previo
                    if (!isset($act['actividad']) && isset($act['actividad_realizada'])) {
                        $actividades[$i]['actividad'] = $act['actividad_realizada'];
                    }
                    // Mapear 'fecha_actividad' -> 'fecha' si viene con nombre previo
                    if (!isset($act['fecha']) && isset($act['fecha_actividad'])) {
                        $actividades[$i]['fecha'] = $act['fecha_actividad'];
                    }
                    // Mapear 'logros_obtenidos' -> 'resultado_aprendizaje' si viene con nombre previo
                    if (!isset($act['resultado_aprendizaje']) && isset($act['logros_obtenidos'])) {
                        $actividades[$i]['resultado_aprendizaje'] = $act['logros_obtenidos'];
                    }
                    // Asignar número si falta
                    if (!isset($act['numero'])) {
                        $actividades[$i]['numero'] = $i + 1;
                    }
                }
            }
            $request->merge(['actividades' => $actividades]);
        }
    }

    /**
     * Procesar imágenes de evidencias.
     * En el Escenario Recomendado (Persistencia en Base de Datos):
     * Mantiene las cadenas Base64 directamente en la columna JSON de PostgreSQL
     * para que nunca se pierdan ante reinicios de disco efímero en Render ni fallen con 404 o 429.
     */
    private function procesarEvidencias(Request $request, array $existentes = []): array
    {
        $urls = $existentes;

        if ($request->has('evidencias') && is_array($request->evidencias)) {
            $urls = [];
            foreach ($request->evidencias as $index => $item) {
                if (is_string($item) && preg_match('#^data:image/(\w+);base64,#i', $item, $matches)) {
                    // Guardar copia de respaldo en disco público si está disponible
                    try {
                        $ext = strtolower($matches[1]);
                        $decoded = base64_decode(preg_replace('#^data:image/\w+;base64,#i', '', $item));
                        $filename = 'evidencia_' . time() . "_{$index}." . $ext;
                        $path = "reportes/evidencias/{$filename}";
                        Storage::disk('public')->put($path, $decoded);
                    } catch (\Throwable $e) {
                        // Silencioso: la prioridad es la persistencia Base64 en PostgreSQL
                    }
                    // Retornar la cadena Base64 directamente para persistencia en BD
                    $urls[] = $item;
                } elseif (is_string($item)) {
                    $urls[] = $item;
                }
            }
        }

        if ($request->hasFile('imagenes')) {
            foreach ($request->file('imagenes') as $file) {
                $path = Storage::disk('public')->putFile('reportes/evidencias', $file);
                if (is_string($path) && $path !== '') {
                    $urls[] = "/api/storage/{$path}";
                }
            }
        }

        return $urls;
    }

    /**
     * Valida la estructura del payload de reporte.
     */
    private function validarDatosReporte(Request $request, bool $esActualizacion = false): array
    {
        $reglas = [
            'area_pasantia' => 'required|string|max:150',
            'nombre_pasante' => 'required|string|max:150',
            'mes' => 'required|string|max:50',
            'fecha_inicio' => 'required|date',
            'fecha_fin' => 'required|date|after_or_equal:fecha_inicio',
            'objetivo' => 'required|string',
            'estado' => 'nullable|string|in:Enviado,En revisión,Aprobado,Observado',
            'evidencias' => 'nullable|array|max:10',
            'actividades' => $esActualizacion ? 'nullable|array' : 'required|array|min:1',
            'actividades.*.numero' => 'nullable|integer',
            'actividades.*.actividad' => 'required|string',
            'actividades.*.fecha' => 'required|date',
            'actividades.*.resultado_aprendizaje' => 'required|string',
        ];

        if (!$esActualizacion) {
            $reglas['pasante_id'] = 'nullable|integer';
            $reglas['user_id'] = 'nullable|integer';
        }

        return $request->validate($reglas, [
            'area_pasantia.required' => 'El área de pasantía es requerida.',
            'nombre_pasante.required' => 'El nombre del pasante es requerido.',
            'mes.required' => 'El mes del reporte es requerido.',
            'fecha_inicio.required' => 'La fecha de inicio es requerida.',
            'fecha_fin.required' => 'La fecha de finalización es requerida.',
            'fecha_fin.after_or_equal' => 'La fecha de finalización debe ser igual o posterior a la fecha de inicio.',
            'objetivo.required' => 'El objetivo del reporte es requerido.',
            'actividades.required' => 'Debe registrar al menos una actividad realizada.',
            'actividades.min' => 'Debe registrar al menos una actividad realizada.',
            'actividades.*.actividad.required' => 'La descripción de la actividad es requerida.',
            'actividades.*.fecha.required' => 'La fecha de la actividad es requerida.',
            'actividades.*.resultado_aprendizaje.required' => 'El resultado de aprendizaje es requerido.',
        ]);
    }

    /**
     * Crea actividades realizadas asociadas a un reporte.
     */
    private function guardarActividades(Reporte $reporte, array $actividades): void
    {
        foreach ($actividades as $index => $act) {
            $reporte->actividades()->create([
                'numero' => $act['numero'] ?? ($index + 1),
                'actividad' => $act['actividad'],
                'fecha' => $act['fecha'],
                'resultado_aprendizaje' => $act['resultado_aprendizaje'],
            ]);
        }
    }

    /**
     * Registra historial y notificaciones para nuevo reporte.
     */
    private function registrarEventosNuevoReporte(Reporte $reporte, int $userId, array $validated, array $urlsEvidencias): void
    {
        try {
            $progresoActual = \App\Models\HistorialProgreso::calcularProgresoActual($userId);
            $enlaceReporte = '/reportes/' . $reporte->id;

            \App\Models\HistorialProgreso::registrar(
                $userId,
                'reportes',
                'Creación de reporte',
                [
                    'descripcion' => "Creación de reporte del mes de {$validated['mes']}",
                    'accion_texto' => 'Ver reporte',
                    'accion_url' => $enlaceReporte,
                    'progreso' => $progresoActual,
                    'fecha_exacta' => now()->subMinutes(1)->toDateTimeString(),
                ]
            );

            \App\Models\HistorialProgreso::registrar(
                $userId,
                'reportes',
                'Envío de reporte',
                [
                    'descripcion' => "Envío de reporte del mes de {$validated['mes']}",
                    'accion_texto' => 'Ver reporte',
                    'accion_url' => $enlaceReporte,
                    'progreso' => $progresoActual,
                    'fecha_exacta' => now()->toDateTimeString(),
                ]
            );

            \App\Models\Notificacion::crearNotificacion(
                $userId,
                'Reporte enviado',
                "El reporte del mes de {$validated['mes']} ha sido enviado exitosamente.",
                [
                    'tipo' => 'reporte',
                    'origen_tipo' => 'sistema',
                    'remitente_nombre' => 'Notificaciones',
                    'enlace' => $enlaceReporte,
                ]
            );

            if (!empty($urlsEvidencias)) {
                \App\Models\HistorialProgreso::registrar(
                    $userId,
                    'anexos',
                    'Anexo agregado al reporte',
                    [
                        'descripcion' => "Se han adjuntado imágenes de evidencia al reporte del mes de {$validated['mes']}",
                        'accion_texto' => 'Ver reporte',
                        'accion_url' => $enlaceReporte,
                        'progreso' => $progresoActual,
                        'fecha_exacta' => now()->toDateTimeString(),
                    ]
                );
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('No se pudo registrar historial o notificación para reporte: ' . $e->getMessage());
        }
    }

    /**
     * Registra historial y notificaciones para actualización de reporte.
     *
     * @param  array{mes: string, actividades_antes: int, actividades_despues: int, evidencias_antes: int, evidencias_despues: int}  $datosActualizacion
     */
    private function registrarEventosActualizacionReporte(
        Reporte $reporte,
        int $userId,
        array $datosActualizacion
    ): void {
        try {
            $progresoActual = \App\Models\HistorialProgreso::calcularProgresoActual($userId);
            $mesReporte = $datosActualizacion['mes'];
            $enlaceReporte = '/reportes/' . $reporte->id;

            $seAgregoActividad = ($datosActualizacion['actividades_despues'] > $datosActualizacion['actividades_antes']);
            $seAgregoEvidencia = ($datosActualizacion['evidencias_despues'] > $datosActualizacion['evidencias_antes']);

            if ($seAgregoActividad && $seAgregoEvidencia) {
                \App\Models\HistorialProgreso::registrar(
                    $userId,
                    'reportes',
                    'Nueva actividad agregada',
                    [
                        'descripcion' => "Se ha agregado una nueva actividad al reporte del mes de {$mesReporte}",
                        'accion_texto' => 'Ver reporte',
                        'accion_url' => $enlaceReporte,
                        'progreso' => $progresoActual,
                        'fecha_exacta' => now()->subSeconds(2)->toDateTimeString(),
                    ]
                );

                \App\Models\HistorialProgreso::registrar(
                    $userId,
                    'anexos',
                    'Anexo agregado al reporte',
                    [
                        'descripcion' => "Se ha agregado una nueva imagen de evidencia al reporte del mes de {$mesReporte}",
                        'accion_texto' => 'Ver reporte',
                        'accion_url' => $enlaceReporte,
                        'progreso' => $progresoActual,
                        'fecha_exacta' => now()->toDateTimeString(),
                    ]
                );

                \App\Models\Notificacion::crearNotificacion(
                    $userId,
                    'Cambios en reporte',
                    "Se ha agregado una nueva actividad y una nueva imagen de evidencia al reporte del mes de {$mesReporte}.",
                    [
                        'tipo' => 'reporte',
                        'origen_tipo' => 'sistema',
                        'remitente_nombre' => 'Notificaciones',
                        'enlace' => $enlaceReporte,
                    ]
                );
            } elseif ($seAgregoActividad === true) {
                \App\Models\HistorialProgreso::registrar(
                    $userId,
                    'reportes',
                    'Nueva actividad agregada',
                    [
                        'descripcion' => "Se ha agregado una nueva actividad al reporte del mes de {$mesReporte}",
                        'accion_texto' => 'Ver reporte',
                        'accion_url' => $enlaceReporte,
                        'progreso' => $progresoActual,
                        'fecha_exacta' => now()->toDateTimeString(),
                    ]
                );

                \App\Models\Notificacion::crearNotificacion(
                    $userId,
                    'Nueva actividad en reporte',
                    "Se ha agregado una nueva actividad al reporte del mes de {$mesReporte}.",
                    [
                        'tipo' => 'reporte',
                        'origen_tipo' => 'sistema',
                        'remitente_nombre' => 'Notificaciones',
                        'enlace' => $enlaceReporte,
                    ]
                );
            } elseif ($seAgregoEvidencia === true) {
                \App\Models\HistorialProgreso::registrar(
                    $userId,
                    'anexos',
                    'Anexo agregado al reporte',
                    [
                        'descripcion' => "Se ha agregado una nueva imagen de evidencia al reporte del mes de {$mesReporte}",
                        'accion_texto' => 'Ver reporte',
                        'accion_url' => $enlaceReporte,
                        'progreso' => $progresoActual,
                        'fecha_exacta' => now()->toDateTimeString(),
                    ]
                );

                \App\Models\Notificacion::crearNotificacion(
                    $userId,
                    'Nueva imagen en reporte',
                    "Se ha agregado una nueva imagen de evidencia al reporte del mes de {$mesReporte}.",
                    [
                        'tipo' => 'reporte',
                        'origen_tipo' => 'sistema',
                        'remitente_nombre' => 'Notificaciones',
                        'enlace' => $enlaceReporte,
                    ]
                );
            } else {
                \App\Models\HistorialProgreso::registrar(
                    $userId,
                    'reportes',
                    'Actualización de reporte',
                    [
                        'descripcion' => "Se han actualizado los datos del reporte del mes de {$mesReporte}",
                        'accion_texto' => 'Ver reporte',
                        'accion_url' => $enlaceReporte,
                        'progreso' => $progresoActual,
                        'fecha_exacta' => now()->toDateTimeString(),
                    ]
                );

                \App\Models\Notificacion::crearNotificacion(
                    $userId,
                    'Reporte actualizado',
                    "El reporte del mes de {$mesReporte} ha sido actualizado correctamente.",
                    [
                        'tipo' => 'reporte',
                        'origen_tipo' => 'sistema',
                        'remitente_nombre' => 'Notificaciones',
                        'enlace' => $enlaceReporte,
                    ]
                );
            }
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('No se pudo registrar historial o notificación de actualización de reporte: ' . $e->getMessage());
        }
    }

    /**
     * Extrae la ruta relativa en disco a partir de una URL pública de almacenamiento.
     */
    private function rutaRelativaDeAlmacenamiento(string $url): string
    {
        return str_replace('/api/storage/', '', $url);
    }
}