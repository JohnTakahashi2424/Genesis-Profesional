<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use App\Models\InformeFinal;
use App\Models\PresupuestoItem;
use App\Models\Reporte;
use App\Models\Pasante;
use App\Models\User;
use App\Models\HistorialProgreso;
use App\Models\Notificacion;

class InformeFinalController extends Controller
{
    /**
     * Obtener datos iniciales para el formulario del Informe Final.
     * Carga:
     * - Datos del pasante autenticado
     * - Empresa / Institución donde se realiza la pasantía
     * - Lista de reportes mensuales disponibles para adjuntar (con estado Aprobado o registrados)
     * - Columnas y filas por defecto para la tabla de presupuesto dinámico
     *
     * GET /api/informes-finales/formulario-inicial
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
        $institucionSugerida = $pasante->institucion ?? $pasante->empresa ?? '';

        // Obtener los reportes mensuales creados por este pasante
        $reportesQuery = Reporte::with('actividades')->withCount('actividades');
        if ($userId !== null) {
            $reportesQuery->where('user_id', $userId);
        }
        $reportesDisponibles = $this->ordenarReportesPorMes($reportesQuery->get());

        // Mapear única y exclusivamente los reportes reales creados por este usuario
        $reportesFormateados = $reportesDisponibles->map(function ($rep) {
            return [
                'id' => $rep->id,
                'mes' => $rep->mes,
                'periodo' => $rep->periodo,
                'actividades_desarrolladas' => $rep->actividades_count ?? ($rep->actividades ? $rep->actividades->count() : ($rep->actividades_desarrolladas ?? 0)),
                'estado' => $rep->estado,
                'aprobado' => strtolower($rep->estado) === 'aprobado',
            ];
        });

        // Construir columnas del presupuesto desde el primer reporte mensual hasta el último
        $mesesAbrev = [
            1 => 'Ene.', 2 => 'Feb.', 3 => 'Mar.', 4 => 'Abr.',
            5 => 'May.', 6 => 'Junio', 7 => 'Jul.', 8 => 'Agos.',
            9 => 'Sept.', 10 => 'Oct.', 11 => 'Nov.', 12 => 'Dic.'
        ];
        $mesesNum = [
            'enero' => 1,
            'ene' => 1,
            'ener' => 1,
            'febrero' => 2,
            'feb' => 2,
            'febr' => 2,
            'marzo' => 3,
            'mar' => 3,
            'abril' => 4,
            'abr' => 4,
            'mayo' => 5,
            'may' => 5,
            'junio' => 6,
            'jun' => 6,
            'julio' => 7,
            'jul' => 7,
            'agosto' => 8,
            'ago' => 8,
            'agost' => 8,
            'septiembre' => 9,
            'sep' => 9,
            'sept' => 9,
            'setiembre' => 9,
            'octubre' => 10,
            'oct' => 10,
            'noviembre' => 11,
            'nov' => 11,
            'diciembre' => 12,
            'dic' => 12,
        ];
        $mesesIdentificados = [];
        foreach ($reportesFormateados as $rep) {
            $m = strtolower(trim((string)$rep['mes']));
            foreach ($mesesNum as $k => $num) {
                if (str_starts_with($m, $k)) {
                    $mesesIdentificados[$num] = true;
                    break;
                }
            }
        }
        ksort($mesesIdentificados);
        $columnasDinamicas = [];
        foreach (array_keys($mesesIdentificados) as $mesNum) {
            if (isset($mesesAbrev[$mesNum])) {
                $columnasDinamicas[] = $mesesAbrev[$mesNum];
            }
        }
        // Si no hay reportes mensuales creados aún, dejar las columnas vacías
        // Se irán autogenerando dinámicamente a medida que el usuario suba sus reportes

        $itemsDefecto = [
            [
                'gasto' => 'Comida',
                'orden' => 1,
                'montos' => !empty($columnasDinamicas) ? array_fill_keys($columnasDinamicas, 0) : new \stdClass(),
                'total' => 0,
            ],
            [
                'gasto' => 'Pasaje',
                'orden' => 2,
                'montos' => !empty($columnasDinamicas) ? array_fill_keys($columnasDinamicas, 0) : new \stdClass(),
                'total' => 0,
            ],
        ];

        return response()->json([
            'exito' => true,
            'data' => [
                'user_id' => $user?->id,
                'pasante_id' => $pasante?->id,
                'nombre_pasante' => $nombreCompleto,
                'institucion' => $institucionSugerida,
                'reportes_disponibles' => $reportesFormateados,
                'presupuesto_columnas_sugeridas' => $columnasDinamicas,
                'presupuesto_items_sugeridos' => $itemsDefecto,
            ]
        ]);
    }

    /**
     * Listar los informes finales registrados.
     * Soporta filtros de búsqueda, estado y usuario.
     *
     * GET /api/informes-finales
     */
    public function index(Request $request)
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        $query = InformeFinal::with(['reportes', 'presupuestoItems'])
            ->withCount('reportes')
            ->orderByDesc('created_at');

        $esAdmin = $this->esAdminOVicedecano($request);
        $esSup = $this->esSupervisor($request);

        if ($request->filled('user_id')) {
            $targetUserId = (int) $request->query('user_id');
            if (!$this->puedeAccederARecurso($request, $targetUserId)) {
                return $this->respuestaNoAutorizado('No tienes permiso para consultar los informes finales de otro usuario.');
            }
            $query->where('user_id', $targetUserId);
        } elseif (!$esAdmin) {
            if ($esSup) {
                $assignedUserIds = $this->obtenerUserIdsAsignadosASupervisor($authUserId);
                if (empty($assignedUserIds)) {
                    return response()->json(['exito' => true, 'data' => []]);
                }
                $query->whereIn('user_id', $assignedUserIds);
            } else {
                $query->where('user_id', $authUserId);
            }
        }

        // Filtro de búsqueda por institución, pasante o presentación
        if ($request->filled('search')) {
            $search = $request->query('search');
            $query->where(function ($q) use ($search) {
                $q->where('nombre_pasante', 'ilike', "%{$search}%")
                  ->orWhere('institucion', 'ilike', "%{$search}%")
                  ->orWhere('presentacion', 'ilike', "%{$search}%");
            });
        }

        // Filtro por estado
        if ($request->filled('estado') && $request->query('estado') !== 'Todos') {
            $query->where('estado', $request->query('estado'));
        }

        $informes = $query->get();

        return response()->json([
            'exito' => true,
            'total' => $informes->count(),
            'data' => $informes,
        ]);
    }

    /**
     * Obtener un informe final específico con todas sus relaciones cargadas.
     *
     * GET /api/informes-finales/{id}
     */
    public function show(Request $request, $id)
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        $informe = InformeFinal::with([
            'user',
            'pasante',
            'reportes.actividades',
            'presupuestoItems',
        ])->find($id);

        if ($informe === null) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Informe final no encontrado.',
            ], 404);
        }

        if (!$this->puedeAccederARecurso($request, (int) $informe->user_id)) {
            return $this->respuestaNoAutorizado('No tienes permiso para consultar este informe final.');
        }

        return response()->json([
            'exito' => true,
            'data' => $informe,
        ]);
    }

    /**
     * Crear y guardar un nuevo Informe Final.
     * Almacena:
     * - Datos descriptivos generales
     * - Relación N:M con los reportes mensuales seleccionados
     * - Presupuesto dinámico (columnas de meses y filas de gastos)
     * - Archivos anexos adjuntos
     * - Generación de notificación y registro en historial de progreso
     *
     * POST /api/informes-finales
     */
    public function store(Request $request)
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        $this->normalizarDatosRequest($request);

        $validator = Validator::make($request->all(), [
            'nombre_pasante'          => 'nullable|string|max:150',
            'institucion'             => 'required|string|max:200',
            'presentacion'            => 'required|string',
            'generalidades'           => 'required|string',
            'procedimiento_pasantia'  => 'required|string',
            'descripcion_empresa'     => 'required|string',
            'descripcion_pasantia'    => 'required|string',
            'estado'                  => 'nullable|string|in:Borrador,Enviado,En revisión,Aprobado,Observado',
            'reportes_ids'            => 'nullable|array',
            'reportes_ids.*'          => 'integer|exists:reportes,id',
            'presupuesto_columnas'    => 'nullable|array',
            'presupuesto_columnas.*'  => 'string|max:50',
            'presupuesto_items'       => 'nullable|array',
            'presupuesto_items.*.gasto'  => 'required|string|max:100',
            'presupuesto_items.*.orden'  => 'nullable|integer',
            'presupuesto_items.*.montos' => 'nullable|array',
            'anexos'                  => 'nullable',
            'user_id'                 => 'nullable|integer|exists:users,id',
            'pasante_id'              => 'nullable|integer|exists:pasantes,id',
        ], [
            'institucion.required'            => 'La institución donde se realizó la pasantía es obligatoria.',
            'presentacion.required'           => 'El campo presentación es obligatorio.',
            'generalidades.required'          => 'El campo generalidades es obligatorio.',
            'procedimiento_pasantia.required' => 'El procedimiento para el proceso de la pasantía es obligatorio.',
            'descripcion_empresa.required'    => 'La descripción de la institución o empresa es obligatoria.',
            'descripcion_pasantia.required'   => 'La descripción de la pasantía es obligatoria.',
            'reportes_ids.*.exists'           => 'Uno de los reportes mensuales seleccionados no existe en el sistema.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Por favor verifique los datos del formulario.',
                'errores' => $validator->errors(),
            ], 422);
        }

        try {
            if ($errorAnexos = $this->validarAnexosRequest($request)) {
                return response()->json([
                    'exito' => false,
                    'mensaje' => 'Uno o más anexos contienen URLs o formatos no permitidos.',
                    'errores' => ['anexos' => [$errorAnexos]],
                ], 422);
            }
        } catch (\RuntimeException $e) {
            return response()->json([
                'exito' => false,
                'mensaje' => $e->getMessage(),
                'errores' => ['anexos' => [$e->getMessage()]],
            ], 422);
        }

        $validated = $validator->validated();

        $esAdmin = $this->esAdminOVicedecano($request);
        if ($request->filled('user_id') && (int) $validated['user_id'] !== $authUserId && !$esAdmin) {
            return $this->respuestaNoAutorizado('No tienes permiso para registrar un informe final a nombre de otro usuario.');
        }

        if ($request->filled('pasante_id') && !$esAdmin) {
            $pasanteObjetivo = Pasante::find((int) $validated['pasante_id']);
            if ($pasanteObjetivo === null || (int) $pasanteObjetivo->user_id !== $authUserId) {
                return $this->respuestaNoAutorizado('No tienes permiso para registrar un informe final para otro pasante.');
            }
        }

        // Resolver usuario y pasante estrictamente desde JWT salvo vice_decano/admin
        $userId = $esAdmin ? (int) ($validated['user_id'] ?? $authUserId) : $authUserId;

        $pasanteId = $esAdmin ? ($validated['pasante_id'] ?? null) : null;
        if (empty($pasanteId) && $userId > 0) {
            $pasante = Pasante::where('user_id', $userId)->first();
            $pasanteId = $pasante?->id;
        }

        // Si no se proporcionó el nombre del pasante, resolverlo desde el User
        $nombrePasante = $validated['nombre_pasante'] ?? null;
        if (empty($nombrePasante) && $userId > 0) {
            $u = User::find($userId);
            $nombrePasante = $u ? trim("{$u->nombres} {$u->apellidos}") : 'Pasante';
        }

        // Procesar archivos anexos (soporta multipart y URLs previas)
        $anexosGuardados = $this->procesarAnexos($request);

        // Columnas de presupuesto por defecto si no se enviaron
        $columnasPresupuesto = $validated['presupuesto_columnas'] ?? ['Ene.', 'Feb.', 'Mar.', 'Abr.', 'May.', 'Junio', 'Jul.'];

        $informe = DB::transaction(function () use ($validated, $userId, $pasanteId, $nombrePasante, $anexosGuardados, $columnasPresupuesto) {
            // 1. Crear el informe final principal
            $informe = InformeFinal::create([
                'user_id'                 => $userId,
                'pasante_id'              => $pasanteId,
                'nombre_pasante'          => $nombrePasante,
                'institucion'             => $validated['institucion'],
                'presentacion'            => $validated['presentacion'],
                'generalidades'           => $validated['generalidades'],
                'procedimiento_pasantia'  => $validated['procedimiento_pasantia'],
                'descripcion_empresa'     => $validated['descripcion_empresa'],
                'descripcion_pasantia'    => $validated['descripcion_pasantia'],
                'anexos'                  => $anexosGuardados,
                'presupuesto_columnas'    => $columnasPresupuesto,
                'presupuesto_total'       => 0,
                'estado'                  => $validated['estado'] ?? 'Enviado',
            ]);

            // 2. Asociar reportes mensuales seleccionados vía tabla pivote
            if (!empty($validated['reportes_ids'])) {
                $informe->reportes()->sync($validated['reportes_ids']);
            }

            // 3. Crear filas dinámicas del presupuesto
            $totalGeneralPresupuesto = $this->crearFilasPresupuesto($informe, $validated['presupuesto_items'] ?? []);
            $informe->update(['presupuesto_total' => $totalGeneralPresupuesto]);

            return $informe;
        });

        // 4. Registrar en historial y notificaciones fuera de la transacción
        $this->registrarEventosInforme($informe, (int)$userId);

        return response()->json([
            'exito' => true,
            'mensaje' => 'Informe final registrado exitosamente.',
            'data' => $informe->load(['reportes', 'presupuestoItems']),
        ], 201);
    }

    /**
     * Actualizar un informe final existente.
     *
     * PUT /api/informes-finales/{id}
     */
    public function update(Request $request, $id)
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        $informe = InformeFinal::with(['presupuestoItems', 'reportes'])->find($id);

        if ($informe === null) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Informe final no encontrado.',
            ], 404);
        }

        if ((int) $informe->user_id !== $authUserId) {
            return $this->respuestaNoAutorizado('No tienes permiso para actualizar este informe final.');
        }

        $this->normalizarDatosRequest($request);

        $validator = Validator::make($request->all(), [
            'nombre_pasante'          => 'nullable|string|max:150',
            'institucion'             => 'sometimes|required|string|max:200',
            'presentacion'            => 'sometimes|required|string',
            'generalidades'           => 'sometimes|required|string',
            'procedimiento_pasantia'  => 'sometimes|required|string',
            'descripcion_empresa'     => 'sometimes|required|string',
            'descripcion_pasantia'    => 'sometimes|required|string',
            'estado'                  => 'nullable|string|in:Borrador,Enviado,En revisión,Aprobado,Observado',
            'reportes_ids'            => 'nullable|array',
            'reportes_ids.*'          => 'integer|exists:reportes,id',
            'presupuesto_columnas'    => 'nullable|array',
            'presupuesto_columnas.*'  => 'string|max:50',
            'presupuesto_items'       => 'nullable|array',
            'presupuesto_items.*.gasto'  => 'required_with:presupuesto_items|string|max:100',
            'presupuesto_items.*.orden'  => 'nullable|integer',
            'presupuesto_items.*.montos' => 'nullable|array',
            'anexos'                  => 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Error de validación al actualizar el informe.',
                'errores' => $validator->errors(),
            ], 422);
        }

        $anexosActuales = $informe->anexos ?? [];

        try {
            if ($errorAnexos = $this->validarAnexosRequest($request, $anexosActuales)) {
                return response()->json([
                    'exito' => false,
                    'mensaje' => 'Uno o más anexos contienen URLs o formatos no permitidos.',
                    'errores' => ['anexos' => [$errorAnexos]],
                ], 422);
            }
        } catch (\RuntimeException $e) {
            return response()->json([
                'exito' => false,
                'mensaje' => $e->getMessage(),
                'errores' => ['anexos' => [$e->getMessage()]],
            ], 422);
        }

        $validated = $validator->validated();

        // Procesar archivos anexos mezclando existentes y nuevos
        $anexosNuevos = $this->procesarAnexos($request, $anexosActuales);

        return DB::transaction(function () use ($informe, $validated, $anexosNuevos) {
            // Actualizar campos principales
            $camposActualizables = [
                'nombre_pasante',
                'institucion',
                'presentacion',
                'generalidades',
                'procedimiento_pasantia',
                'descripcion_empresa',
                'descripcion_pasantia',
                'estado',
                'presupuesto_columnas',
            ];

            foreach ($camposActualizables as $campo) {
                if (array_key_exists($campo, $validated)) {
                    $informe->{$campo} = $validated[$campo];
                }
            }

            $informe->anexos = $anexosNuevos;

            // Sincronizar reportes adjuntos si se enviaron
            if (array_key_exists('reportes_ids', $validated)) {
                $informe->reportes()->sync($validated['reportes_ids'] ?? []);
            }

            // Sincronizar items del presupuesto
            if (array_key_exists('presupuesto_items', $validated)) {
                // Eliminar items previos y recrear para garantizar coherencia
                $informe->presupuestoItems()->delete();

                $totalGeneral = 0;
                foreach ($validated['presupuesto_items'] as $index => $itemData) {
                    $montos = $itemData['montos'] ?? [];
                    $montosLimpios = [];
                    $totalFila = 0;
                    foreach ($montos as $col => $val) {
                        $valNum = (float)$val;
                        $montosLimpios[$col] = $valNum;
                        $totalFila += $valNum;
                    }

                    $informe->presupuestoItems()->create([
                        'gasto'  => $itemData['gasto'],
                        'orden'  => $itemData['orden'] ?? ($index + 1),
                        'montos' => $montosLimpios,
                        'total'  => $totalFila,
                    ]);

                    $totalGeneral += $totalFila;
                }

                $informe->presupuesto_total = $totalGeneral;
            }

            $informe->save();

            return response()->json([
                'exito' => true,
                'mensaje' => 'Informe final actualizado correctamente.',
                'data' => $informe->load(['reportes', 'presupuestoItems']),
            ]);
        });
    }

    /**
     * Eliminar un informe final y sus anexos almacenados en disco.
     *
     * DELETE /api/informes-finales/{id}
     */
    public function destroy(Request $request, $id)
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        $informe = InformeFinal::find($id);

        if ($informe === null) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Informe final no encontrado.',
            ], 404);
        }

        if ((int) $informe->user_id !== $authUserId) {
            return $this->respuestaNoAutorizado('No tienes permiso para eliminar este informe final.');
        }

        // Eliminar archivos físicos de anexos propios solo si ningún otro informe los referencia
        if (!empty($informe->anexos) && is_array($informe->anexos)) {
            $urlsOtrosInformes = $this->obtenerUrlsAnexosDeOtrosInformes((int) $informe->id);
            foreach ($informe->anexos as $anexo) {
                $rawUrl = is_array($anexo) ? ($anexo['url'] ?? '') : (is_string($anexo) ? $anexo : '');
                if (!is_string($rawUrl)) {
                    continue;
                }
                $normalizada = $this->normalizarUrlAnexoParaComparacion($rawUrl);
                if ($this->esRutaStorageAnexoPropia($normalizada) && !isset($urlsOtrosInformes[$normalizada])) {
                    $storagePath = substr($normalizada, strlen('/api/storage/'));
                    Storage::disk('public')->delete($storagePath);
                }
            }
        }

        $informe->delete();

        return response()->json([
            'exito' => true,
            'mensaje' => 'Informe final eliminado correctamente.',
        ]);
    }

    /**
     * Cambiar el estado del informe final (para uso de supervisores/administración).
     * Estados: 'En revisión', 'Aprobado', 'Observado'.
     *
     * PATCH /api/informes-finales/{id}/estado
     */
    public function cambiarEstado(Request $request, $id)
    {
        $authUserId = $this->obtenerUsuarioIdJwt($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        if (!$this->esUsuarioPrivilegiado($request)) {
            return $this->respuestaNoAutorizado('Solo el personal autorizado puede cambiar el estado de un informe final.');
        }

        $validator = Validator::make($request->all(), [
            'estado'        => 'required|string|in:Borrador,Enviado,En revisión,Aprobado,Observado',
            'observaciones' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Estado no válido.',
                'errores' => $validator->errors(),
            ], 422);
        }

        $informe = InformeFinal::find($id);

        if ($informe === null) {
            return response()->json([
                'exito' => false,
                'mensaje' => 'Informe final no encontrado.',
            ], 404);
        }

        if (!$this->puedeSupervisarUsuario($request, (int) $informe->user_id)) {
            return $this->respuestaNoAutorizado('No tienes permiso para cambiar el estado del informe final de un pasante no asignado.');
        }

        $nuevoEstado = $request->input('estado');
        $informe->estado = $nuevoEstado;
        $informe->save();

        // Notificar al estudiante y registrar en historial
        try {
            $esObservado = ($nuevoEstado === 'Observado');
            $esAprobado = ($nuevoEstado === 'Aprobado');

            $tituloNotif = $esObservado
                ? 'Observaciones en Informe Final'
                : ($esAprobado ? 'Informe Final Aprobado' : 'Estado de Informe Final Actualizado');

            $mensajeNotif = $esObservado
                ? ($request->input('observaciones') ?: "Se han realizado observaciones a tu informe final de {$informe->institucion}. Por favor revisa y corrige los puntos indicados.")
                : "Tu informe final para {$informe->institucion} ha sido marcado como {$nuevoEstado}.";

            Notificacion::crearNotificacion(
                (int) $informe->user_id,
                $tituloNotif,
                $mensajeNotif,
                [
                    'tipo' => $esObservado ? 'observacion' : 'reporte',
                    'origen_tipo' => $esObservado ? 'usuario' : 'sistema',
                    'remitente_nombre' => $esObservado ? 'Jenny Flores' : 'Notificaciones',
                    'enlace' => '/reportes/informe-final/' . $informe->id,
                ]
            );

            HistorialProgreso::registrar(
                (int) $informe->user_id,
                'reportes',
                $tituloNotif,
                [
                    'descripcion' => $mensajeNotif,
                    'accion_texto' => 'Ver informe final',
                    'accion_url' => '/reportes/informe-final/' . $informe->id,
                    'progreso' => 100,
                ]
            );
        } catch (\Throwable $e) {
            Log::warning('No se pudo generar notificación de cambio de estado de informe final: ' . $e->getMessage());
        }

        return response()->json([
            'exito' => true,
            'mensaje' => "Estado del informe final actualizado a {$nuevoEstado}.",
            'data' => $informe,
        ]);
    }

    /**
     * Normalizar arrays que puedan venir serializados como string JSON en FormData.
     */
    private function normalizarDatosRequest(Request $request): void
    {
        // Normalizar reportes_ids
        if ($request->has('reportes_ids') && is_string($request->reportes_ids)) {
            $decoded = json_decode($request->reportes_ids, true);
            if (is_array($decoded)) {
                $request->merge(['reportes_ids' => $decoded]);
            }
        }

        // Normalizar presupuesto_columnas
        if ($request->has('presupuesto_columnas') && is_string($request->presupuesto_columnas)) {
            $decoded = json_decode($request->presupuesto_columnas, true);
            if (is_array($decoded)) {
                $request->merge(['presupuesto_columnas' => $decoded]);
            }
        }

        // Normalizar presupuesto_items
        if ($request->has('presupuesto_items') && is_string($request->presupuesto_items)) {
            $decoded = json_decode($request->presupuesto_items, true);
            if (is_array($decoded)) {
                $request->merge(['presupuesto_items' => $decoded]);
            }
        }

        // Normalizar anexos si vienen como JSON string
        if ($request->has('anexos') && is_string($request->anexos) && !str_starts_with($request->anexos, 'data:')) {
            $decoded = json_decode($request->anexos, true);
            if (is_array($decoded)) {
                $request->merge(['anexos' => $decoded]);
            }
        }
    }

    private const PREFIJO_STORAGE_ANEXOS = '/api/storage/informes_finales/anexos/';

    private const MIME_BASE64_ANEXOS = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
        'image/jpg' => 'jpg',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        'image/bmp' => 'bmp',
        'image/x-ms-bmp' => 'bmp',
        'image/avif' => 'avif',
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'application/zip' => 'zip',
        'application/x-zip-compressed' => 'zip',
    ];

    private function normalizarUrlAnexoParaComparacion(string $rawUrl): string
    {
        $url = trim($rawUrl);
        if (str_starts_with($url, '/storage/')) {
            return '/api' . $url;
        }
        if (str_starts_with($url, 'storage/')) {
            return '/api/' . $url;
        }
        return $url;
    }

    private function contieneSegmentosPeligrosos(string $valor): bool
    {
        if (preg_match('/[\x00-\x1F\x7F]/', $valor) === 1) {
            return true;
        }
        if (preg_last_error() !== PREG_NO_ERROR) {
            throw new \RuntimeException('Error interno al validar la cadena de ruta del anexo.');
        }
        return str_contains($valor, '..')
            || str_contains($valor, '\\')
            || str_contains($valor, '//')
            || preg_match('/%2e|%2f|%5c/i', $valor) === 1;
    }

    private function esRutaStorageAnexoPropia(string $rawUrl): bool
    {
        $url = $this->normalizarUrlAnexoParaComparacion($rawUrl);
        if ($url === '' || !str_starts_with($url, '/')) {
            return false;
        }
        $decodificada1 = rawurldecode($url);
        $decodificada2 = rawurldecode($decodificada1);

        foreach ([$url, $decodificada1, $decodificada2] as $variante) {
            if ($this->contieneSegmentosPeligrosos($variante)) {
                return false;
            }
        }

        if (!str_starts_with($decodificada2, self::PREFIJO_STORAGE_ANEXOS)) {
            return false;
        }
        if (strlen($decodificada2) <= strlen(self::PREFIJO_STORAGE_ANEXOS)) {
            return false;
        }

        return filter_var('http://localhost' . $url, FILTER_VALIDATE_URL) !== false;
    }

    private function esUrlAnexoPermitida(string $rawUrl): bool
    {
        $url = $this->normalizarUrlAnexoParaComparacion($rawUrl);
        if ($url === '' || preg_match('/[\x00-\x1F\x7F]/', $url) === 1 || str_contains($url, '\\')) {
            return false;
        }
        // Rutas internas nuevas del cliente se rechazan (solo se aceptan en update si ya existen en el informe)
        if (!str_starts_with(strtolower($url), 'https://')) {
            return false;
        }
        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && strtolower((string) parse_url($url, PHP_URL_SCHEME)) === 'https';
    }

    private function obtenerUrlsAnexosDeOtrosInformes(int $excludeId): array
    {
        $mapa = [];
        InformeFinal::where('id', '!=', $excludeId)
            ->select(['id', 'anexos'])
            ->chunkById(200, function ($otros) use (&$mapa): void {
                foreach ($otros as $otro) {
                    if (empty($otro->anexos) || !is_array($otro->anexos)) {
                        continue;
                    }
                    foreach ($otro->anexos as $item) {
                        $raw = is_array($item) ? ($item['url'] ?? '') : (is_string($item) ? $item : '');
                        if (!is_string($raw)) {
                            continue;
                        }
                        $normalizada = $this->normalizarUrlAnexoParaComparacion($raw);
                        if ($normalizada !== '') {
                            $mapa[$normalizada] = true;
                        }
                    }
                }
            });

        return $mapa;
    }

    private function obtenerUrlsAnexosExistentes(array $existentes): array
    {
        $mapa = [];
        foreach ($existentes as $item) {
            $raw = is_array($item) ? ($item['url'] ?? '') : (is_string($item) ? $item : '');
            if (!is_string($raw)) {
                continue;
            }
            $normalizada = $this->normalizarUrlAnexoParaComparacion($raw);
            if ($normalizada !== '' && !preg_match('/^(?:javascript|vbscript|data):/i', $normalizada)) {
                if (str_starts_with($normalizada, '/') && !$this->esRutaStorageAnexoPropia($normalizada)) {
                    continue;
                }
                $mapa[$normalizada] = true;
            }
        }
        return $mapa;
    }

    private function parsearAnexoBase64Seguro(string $valor): ?array
    {
        if (!str_starts_with(strtolower($valor), 'data:')) {
            return null;
        }

        $commaPos = strpos($valor, ',');
        if ($commaPos === false || $commaPos > 256) {
            throw new \RuntimeException('Cabecera data URI inválida en anexo.');
        }

        $header = substr($valor, 0, $commaPos);
        $matched = preg_match('/^data:([a-z0-9.+-]+\/[a-z0-9.+-]+);base64$/i', $header, $matches);
        if ($matched === false || preg_last_error() !== PREG_NO_ERROR) {
            throw new \RuntimeException('Error PCRE al validar cabecera base64 de anexo.');
        }
        if ($matched !== 1) {
            throw new \RuntimeException('Tipo MIME o formato base64 no permitido en anexo.');
        }

        $mime = strtolower($matches[1]);
        if (!isset(self::MIME_BASE64_ANEXOS[$mime])) {
            throw new \RuntimeException('Tipo de archivo base64 no permitido en anexo.');
        }

        $body = str_replace(["\r", "\n", ' ', "\t"], '', substr($valor, $commaPos + 1));
        $binary = base64_decode($body, true);
        if ($binary === false || $binary === '') {
            throw new \RuntimeException('Contenido base64 inválido o vacío en anexo.');
        }

        return [
            'ext' => self::MIME_BASE64_ANEXOS[$mime],
            'binary' => $binary,
        ];
    }

    private function validarAnexosRequest(Request $request, array $anexosExistentes = []): ?string
    {
        if (!$request->has('anexos') || $request->hasFile('anexos')) {
            return null;
        }

        $anexos = $request->input('anexos');
        if ($anexos === null || $anexos === '') {
            return null;
        }

        $existentesMap = $this->obtenerUrlsAnexosExistentes($anexosExistentes);

        if (is_string($anexos)) {
            if ($this->parsearAnexoBase64Seguro($anexos) !== null) {
                return null;
            }
            $normalizada = $this->normalizarUrlAnexoParaComparacion($anexos);
            if (isset($existentesMap[$normalizada]) || $this->esUrlAnexoPermitida($anexos)) {
                return null;
            }
            return 'Solo se permiten URLs https:// válidas o anexos ya asociados a este informe.';
        }

        if (!is_array($anexos)) {
            return 'El formato de anexos es inválido.';
        }

        foreach ($anexos as $item) {
            if (is_string($item)) {
                if ($this->parsearAnexoBase64Seguro($item) !== null) {
                    continue;
                }
                $normalizada = $this->normalizarUrlAnexoParaComparacion($item);
                if (isset($existentesMap[$normalizada]) || $this->esUrlAnexoPermitida($item)) {
                    continue;
                }
                return 'Solo se permiten URLs https:// válidas o anexos ya asociados a este informe.';
            }

            if (!is_array($item)) {
                return 'El formato de anexos es inválido.';
            }

            if (!array_key_exists('url', $item) || $item['url'] === null || trim((string) $item['url']) === '') {
                continue;
            }

            if (!is_string($item['url'])) {
                return 'Solo se permiten URLs https:// válidas o anexos ya asociados a este informe.';
            }

            $normalizada = $this->normalizarUrlAnexoParaComparacion($item['url']);
            if (!isset($existentesMap[$normalizada]) && !$this->esUrlAnexoPermitida($item['url'])) {
                return 'Solo se permiten URLs https:// válidas o anexos ya asociados a este informe.';
            }
        }

        return null;
    }

    /**
     * Procesar y almacenar archivos anexos de manera segura en el almacenamiento público.
     * Soporta archivos multipart (`$request->file('archivos')`), base64 o URLs existentes.
     */
    private function procesarAnexos(Request $request, array $existentes = []): array
    {
        $urls = $existentes;
        $existentesMap = $this->obtenerUrlsAnexosExistentes($existentes);

        // 1. Archivos subidos vía multipart ('archivos' o 'anexos_archivos')
        $archivosSubidos = [];
        if ($request->hasFile('archivos')) {
            $archivosSubidos = is_array($request->file('archivos')) ? $request->file('archivos') : [$request->file('archivos')];
        } elseif ($request->hasFile('anexos')) {
            $archivosSubidos = is_array($request->file('anexos')) ? $request->file('anexos') : [$request->file('anexos')];
        }

        foreach ($archivosSubidos as $archivo) {
            if ($archivo && $archivo->isValid()) {
                $extension = strtolower($archivo->getClientOriginalExtension());
                // Validar extensiones seguras alineadas con el frontend (sin SVG)
                $permitidas = ['pdf', 'doc', 'docx', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp', 'avif', 'xlsx', 'xls', 'zip'];
                if (in_array($extension, $permitidas, true)) {
                    $path = Storage::disk('public')->putFile('informes_finales/anexos', $archivo);
                    if (is_string($path) && $path !== '') {
                        $urls[] = [
                            'nombre' => $archivo->getClientOriginalName(),
                            'url'    => "/api/storage/{$path}",
                            'tipo'   => $extension,
                            'tamano' => $archivo->getSize(),
                        ];
                    }
                }
            }
        }

        // 2. Anexos enviados como array de objetos o URLs directas
        if ($request->has('anexos') && is_array($request->anexos)) {
            foreach ($request->anexos as $index => $item) {
                if (is_string($item) && str_starts_with(strtolower($item), 'data:')) {
                    $parsedBase64 = $this->parsearAnexoBase64Seguro($item);
                    $ext = $parsedBase64['ext'];
                    $decoded = $parsedBase64['binary'];
                    $filename = 'anexo_' . time() . "_{$index}." . $ext;
                    $path = "informes_finales/anexos/{$filename}";
                    Storage::disk('public')->put($path, $decoded);
                    $urls[] = [
                        'nombre' => $filename,
                        'url'    => "/api/storage/{$path}",
                        'tipo'   => $ext,
                        'tamano' => strlen($decoded),
                    ];
                } elseif (is_array($item) && isset($item['url']) && is_string($item['url'])) {
                    $urlNormalizada = $this->normalizarUrlAnexoParaComparacion($item['url']);
                    if (isset($existentesMap[$urlNormalizada]) || $this->esUrlAnexoPermitida($urlNormalizada)) {
                        $item['url'] = $urlNormalizada;
                        $urls[] = $item;
                    }
                } elseif (is_string($item)) {
                    $urlNormalizada = $this->normalizarUrlAnexoParaComparacion($item);
                    if (isset($existentesMap[$urlNormalizada]) || $this->esUrlAnexoPermitida($urlNormalizada)) {
                        $urls[] = [
                            'nombre' => basename(parse_url($urlNormalizada, PHP_URL_PATH) ?: $urlNormalizada),
                            'url'    => $urlNormalizada,
                            'tipo'   => pathinfo(parse_url($urlNormalizada, PHP_URL_PATH) ?: '', PATHINFO_EXTENSION) ?: 'archivo',
                        ];
                    }
                }
            }
        }

        // Eliminar posibles duplicados por URL
        $unicos = [];
        $urlsFinales = [];
        foreach ($urls as $u) {
            if (is_array($u) && isset($u['url']) && is_string($u['url'])) {
                $u['url'] = $this->normalizarUrlAnexoParaComparacion($u['url']);
            } elseif (is_string($u)) {
                $u = $this->normalizarUrlAnexoParaComparacion($u);
            }
            $clave = is_array($u) ? ($u['url'] ?? json_encode($u)) : (string)$u;
            if (!isset($unicos[$clave])) {
                $unicos[$clave] = true;
                $urlsFinales[] = $u;
            }
        }

        return $urlsFinales;
    }

    /**
     * Ordena reportes mensuales descendentemente por año y mes.
     */
    private function ordenarReportesPorMes($reportes)
    {
        $mesesNum = [
            'enero' => 1, 'ene' => 1, 'ener' => 1,
            'febrero' => 2, 'feb' => 2, 'febr' => 2,
            'marzo' => 3, 'mar' => 3,
            'abril' => 4, 'abr' => 4,
            'mayo' => 5, 'may' => 5,
            'junio' => 6, 'jun' => 6,
            'julio' => 7, 'jul' => 7,
            'agosto' => 8, 'ago' => 8, 'agost' => 8,
            'septiembre' => 9, 'sep' => 9, 'sept' => 9, 'setiembre' => 9,
            'octubre' => 10, 'oct' => 10,
            'noviembre' => 11, 'nov' => 11,
            'diciembre' => 12, 'dic' => 12,
        ];

        return $reportes->sort(function ($a, $b) use ($mesesNum) {
            $scoreA = $this->calcularScorePeriodoReporte($a, $mesesNum);
            $scoreB = $this->calcularScorePeriodoReporte($b, $mesesNum);

            return $scoreA === $scoreB ? ($b->id <=> $a->id) : ($scoreB <=> $scoreA);
        })->values();
    }

    private function calcularScorePeriodoReporte($rep, array $mesesNum): int
    {
        $anio = 2026;
        $mes = 0;
        if ($rep->fecha_inicio) {
            $p = explode('-', explode('T', (string)$rep->fecha_inicio)[0]);
            if (count($p) >= 2) {
                $anio = (int)$p[0];
                $mes = (int)$p[1];
            }
        }
        if ($mes === 0 && !empty($rep->mes)) {
            $m = strtolower(trim((string)$rep->mes));
            foreach ($mesesNum as $k => $v) {
                if (str_starts_with($m, $k)) { $mes = $v; break; }
            }
        }
        if (preg_match('/\b(20\d{2})\b/', (string)$rep->periodo, $mA)) {
            $anio = (int)$mA[1];
        }
        return ($anio * 100) + $mes;
    }

    /**
     * Registra las filas dinámicas del presupuesto y calcula el total general.
     */
    private function crearFilasPresupuesto(InformeFinal $informe, array $items): float
    {
        $totalGeneral = 0.0;
        foreach ($items as $index => $itemData) {
            $montos = $itemData['montos'] ?? [];
            $montosLimpios = [];
            $totalFila = 0.0;
            foreach ($montos as $col => $val) {
                $valNum = (float)$val;
                $montosLimpios[$col] = $valNum;
                $totalFila += $valNum;
            }

            $informe->presupuestoItems()->create([
                'gasto'  => $itemData['gasto'],
                'orden'  => $itemData['orden'] ?? ($index + 1),
                'montos' => $montosLimpios,
                'total'  => $totalFila,
            ]);

            $totalGeneral += $totalFila;
        }
        return $totalGeneral;
    }

    /**
     * Registra historial y notificaciones del informe final.
     */
    private function registrarEventosInforme(InformeFinal $informe, int $userId): void
    {
        try {
            $esEnvio = ($informe->estado === 'Enviado');
            $tituloProgreso = $esEnvio ? 'Envío de Informe Final' : 'Creación de Informe Final';
            HistorialProgreso::registrar(
                $userId,
                'reportes',
                $tituloProgreso,
                [
                    'descripcion' => 'Se ha enviado el informe final',
                    'accion_texto' => 'Ver informe final',
                    'accion_url' => '/reportes/informe-final/' . $informe->id,
                    'progreso' => 100,
                ]
            );

            Notificacion::crearNotificacion(
                $userId,
                'Informe final enviado',
                "Tu informe final para {$informe->institucion} ha sido enviado de manera exitosa y se encuentra en revisión.",
                [
                    'tipo' => 'reporte',
                    'origen_tipo' => 'sistema',
                    'remitente_nombre' => 'Notificaciones',
                    'enlace' => '/reportes/informe-final/' . $informe->id,
                ]
            );
        } catch (\Throwable $e) {
            Log::warning('No se pudo registrar notificación/historial para informe final: ' . $e->getMessage());
        }
    }
}

