<?php

namespace App\Http\Controllers;

use App\Models\AuditoriaUsuario;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use App\Services\AccesoInstitucionalService;
use App\Services\PersonalAdministrativoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class GestionUsuariosController extends Controller
{
    private const MAX_POR_PAGINA = 20;

    public function __construct(
        private readonly PersonalAdministrativoService $personalService
    ) {}

    /**
     * Lista paginada en SQL de usuarios del sistema (solo vicedecano, sin datos sensibles).
     */
    public function usuarios(Request $request): JsonResponse
    {
        if ($error = $this->verificarAccesoVicedecano($request)) {
            return $error;
        }

        $validador = Validator::make($request->query(), [
            'search' => 'nullable|string|max:100',
            'rol' => 'nullable|string|in:estudiante,supervisor,vice_decano,todos',
            'estado' => 'nullable|string|in:activo,inactivo,todos',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:20',
        ]);

        if ($validador->fails()) {
            return $this->jsonNoStore([
                'exito' => false,
                'mensaje' => 'Parámetros de búsqueda inválidos.',
                'errores' => $validador->errors(),
            ], 422);
        }

        $search = trim((string) ($request->query('search') ?? ''));
        $rol = strtolower(trim((string) ($request->query('rol') ?? '')));
        $estado = strtolower(trim((string) ($request->query('estado') ?? '')));
        $perPage = min(self::MAX_POR_PAGINA, max(1, (int) ($request->query('per_page') ?? self::MAX_POR_PAGINA)));

        $query = User::query()
            ->select([
                'users.id',
                'users.nombres',
                'users.apellidos',
                'users.correo_institucional',
                'users.rol',
                'users.estado',
                'users.created_at',
            ])
            ->selectRaw(
                "(CASE
                    WHEN (
                        LOWER(TRIM(COALESCE(users.rol, ''))) IN ('supervisor', 'vice_decano')
                        AND EXISTS (
                            SELECT 1 FROM personal_administrativo pa
                            WHERE (pa.user_id = users.id OR LOWER(TRIM(pa.correo_institucional)) = LOWER(TRIM(users.correo_institucional)))
                              AND LOWER(TRIM(COALESCE(pa.estado, ''))) = 'activo'
                        )
                    ) THEN 1
                    WHEN (
                        LOWER(TRIM(COALESCE(users.rol, ''))) IN ('estudiante', 'pasante')
                        AND EXISTS (
                            SELECT 1 FROM estudiantes e
                            WHERE e.es_estudiante_activo = ?
                              AND (
                                  LOWER(TRIM(e.correo_secundario)) = LOWER(TRIM(users.correo_institucional))
                                  OR LOWER(TRIM(e.correo_principal)) = LOWER(TRIM(users.correo_institucional))
                              )
                        )
                    ) THEN 1
                    ELSE 0
                END) AS en_padron",
                [true]
            );

        if ($rol !== '' && $rol !== 'todos') {
            $query->whereRaw('LOWER(TRIM(users.rol)) = ?', [$rol]);
        }

        if ($estado !== '' && $estado !== 'todos') {
            $query->whereRaw('LOWER(TRIM(users.estado)) = ?', [$estado]);
        }

        if ($search !== '') {
            $patron = $this->construirPatronLike($search);
            $query->where(function ($q) use ($patron): void {
                $q->whereRaw("LOWER(TRIM(users.nombres) || ' ' || TRIM(users.apellidos)) LIKE ? ESCAPE '!'", [$patron])
                    ->orWhereRaw("LOWER(TRIM(users.correo_institucional)) LIKE ? ESCAPE '!'", [$patron]);
            });
        }

        $paginador = $query
            ->orderByDesc('users.id')
            ->paginate($perPage);

        $datos = collect($paginador->items())->map(static function (User $user): array {
            $rolNorm = strtolower(trim((string) $user->rol));

            return [
                'id' => (int) $user->id,
                'nombre' => trim("{$user->nombres} {$user->apellidos}"),
                'nombres' => (string) $user->nombres,
                'apellidos' => (string) $user->apellidos,
                'correo' => (string) $user->correo_institucional,
                'rol' => $rolNorm,
                'estado' => strtolower(trim((string) ($user->estado ?? 'activo'))),
                'en_padron' => (bool) ($user->en_padron ?? false),
                'creado_en' => optional($user->created_at)->toISOString(),
            ];
        })->values();

        return $this->jsonNoStore([
            'exito' => true,
            'data' => $datos,
            'meta' => [
                'current_page' => $paginador->currentPage(),
                'last_page' => $paginador->lastPage(),
                'per_page' => $paginador->perPage(),
                'total' => $paginador->total(),
            ],
        ], 200);
    }

    /**
     * Activa o desactiva un usuario con motivo obligatorio al desactivar y auditoría.
     */
    public function cambiarEstadoUsuario(Request $request, int $id): JsonResponse
    {
        if ($error = $this->verificarAccesoVicedecano($request)) {
            return $error;
        }

        $actorId = $this->obtenerUsuarioIdJwt($request);
        if ($actorId === null) {
            return $this->jsonNoStore(['exito' => false, 'mensaje' => 'Usuario no autenticado.'], 401);
        }

        $validador = Validator::make($request->all(), [
            'estado' => 'required|string|in:activo,inactivo',
            'motivo' => 'nullable|string|max:255',
        ]);

        if ($validador->fails()) {
            return $this->jsonNoStore([
                'exito' => false,
                'mensaje' => 'Datos inválidos para actualizar el estado.',
                'errores' => $validador->errors(),
            ], 422);
        }

        $nuevoEstado = strtolower(trim((string) $request->input('estado')));
        $motivo = trim((string) ($request->input('motivo') ?? ''));

        if ($nuevoEstado === 'inactivo' && $motivo === '') {
            return $this->jsonNoStore([
                'exito' => false,
                'mensaje' => 'El motivo es obligatorio para desactivar una cuenta.',
                'errores' => ['motivo' => ['El motivo es obligatorio para desactivar una cuenta.']],
            ], 422);
        }

        $resultado = DB::transaction(function () use ($id, $actorId, $nuevoEstado, $motivo, $request): array {
            $target = User::whereKey($id)->lockForUpdate()->first();
            if ($target === null) {
                return [
                    'status' => 404,
                    'payload' => ['exito' => false, 'mensaje' => 'Usuario no encontrado.'],
                ];
            }

            if ($nuevoEstado === 'inactivo' && (int) $target->id === $actorId) {
                return [
                    'status' => 422,
                    'payload' => [
                        'exito' => false,
                        'mensaje' => 'No puedes desactivar tu propia cuenta.',
                        'errores' => ['estado' => ['No puedes desactivar tu propia cuenta.']],
                    ],
                ];
            }

            $rolObjetivo = strtolower(trim((string) $target->rol));
            if ($nuevoEstado === 'inactivo' && $rolObjetivo === 'vice_decano') {
                if (! $this->personalService->existeOtroVicedecanoActivo(excluirUserId: (int) $target->id)) {
                    return [
                        'status' => 422,
                        'payload' => [
                            'exito' => false,
                            'mensaje' => 'No puedes dejar el sistema sin ningún vicedecano activo.',
                            'errores' => ['estado' => ['Debe permanecer al menos un vicedecano activo en el sistema.']],
                        ],
                    ];
                }
            }

            $estadoAnterior = strtolower(trim((string) ($target->estado ?? 'activo')));
            $correoNorm = AccesoInstitucionalService::normalizarCorreo($target->correo_institucional);
            $personal = in_array($rolObjetivo, AccesoInstitucionalService::ROLES_ADMINISTRATIVOS, true)
                ? PersonalAdministrativo::query()
                    ->where('user_id', $target->id)
                    ->orWhereRaw('LOWER(TRIM(correo_institucional)) = ?', [$correoNorm])
                    ->lockForUpdate()
                    ->first()
                : null;

            $personalEstadoAnterior = $personal ? strtolower(trim((string) ($personal->estado ?? ''))) : null;

            $target->estado = $nuevoEstado;
            $target->save();

            if ($personal !== null) {
                $personal->user_id = $personal->user_id ?? $target->id;
                $personal->estado = $nuevoEstado;
                $personal->save();
            }

            AuditoriaUsuario::create([
                'actor_user_id' => $actorId,
                'objetivo_user_id' => $target->id,
                'objetivo_personal_id' => $personal?->id,
                'accion' => 'cambiar_estado_usuario',
                'valor_anterior' => [
                    'estado' => $estadoAnterior,
                    'personal_estado' => $personalEstadoAnterior,
                ],
                'valor_nuevo' => [
                    'estado' => $nuevoEstado,
                    'personal_estado' => $personal?->estado,
                ],
                'motivo' => $motivo !== '' ? $motivo : null,
                'ip' => $request->ip(),
                'created_at' => now(),
            ]);

            return [
                'status' => 200,
                'payload' => [
                    'exito' => true,
                    'mensaje' => $nuevoEstado === 'activo'
                        ? 'Cuenta activada correctamente.'
                        : 'Cuenta desactivada correctamente.',
                    'data' => [
                        'id' => (int) $target->id,
                        'estado' => $nuevoEstado,
                        'personal_estado' => $personal?->estado,
                    ],
                ],
            ];
        });

        return $this->jsonNoStore($resultado['payload'], $resultado['status']);
    }

    /**
     * Lista paginada en SQL del personal administrativo (solo vicedecano).
     */
    public function indexPersonal(Request $request): JsonResponse
    {
        if ($error = $this->verificarAccesoVicedecano($request)) {
            return $error;
        }

        $validador = Validator::make($request->query(), [
            'search' => 'nullable|string|max:100',
            'rol' => 'nullable|string|in:supervisor,vice_decano,todos',
            'estado' => 'nullable|string|in:activo,inactivo,todos',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:20',
        ]);

        if ($validador->fails()) {
            return $this->jsonNoStore([
                'exito' => false,
                'mensaje' => 'Parámetros de búsqueda inválidos.',
                'errores' => $validador->errors(),
            ], 422);
        }

        $search = trim((string) ($request->query('search') ?? ''));
        $rol = strtolower(trim((string) ($request->query('rol') ?? '')));
        $estado = strtolower(trim((string) ($request->query('estado') ?? '')));
        $perPage = min(self::MAX_POR_PAGINA, max(1, (int) ($request->query('per_page') ?? self::MAX_POR_PAGINA)));

        $query = PersonalAdministrativo::query()
            ->select([
                'id',
                'user_id',
                'titulo',
                'nombres',
                'apellidos',
                'correo_institucional',
                'rol',
                'estado',
                'facultad',
                'created_at',
            ]);

        if ($rol !== '' && $rol !== 'todos') {
            $query->whereRaw('LOWER(TRIM(rol)) = ?', [$rol]);
        }

        if ($estado !== '' && $estado !== 'todos') {
            $query->whereRaw('LOWER(TRIM(estado)) = ?', [$estado]);
        }

        if ($search !== '') {
            $patron = $this->construirPatronLike($search);
            $query->where(function ($q) use ($patron): void {
                $q->whereRaw("LOWER(TRIM(nombres) || ' ' || TRIM(apellidos)) LIKE ? ESCAPE '!'", [$patron])
                    ->orWhereRaw("LOWER(TRIM(correo_institucional)) LIKE ? ESCAPE '!'", [$patron])
                    ->orWhereRaw("LOWER(TRIM(COALESCE(facultad, ''))) LIKE ? ESCAPE '!'", [$patron]);
            });
        }

        $paginador = $query->orderByDesc('id')->paginate($perPage);

        $datos = collect($paginador->items())->map(static fn (PersonalAdministrativo $item): array => [
            'id' => (int) $item->id,
            'user_id' => $item->user_id !== null ? (int) $item->user_id : null,
            'titulo' => $item->titulo,
            'nombres' => (string) $item->nombres,
            'apellidos' => (string) $item->apellidos,
            'nombre_completo' => trim(implode(' ', array_filter([$item->titulo, $item->nombres, $item->apellidos]))),
            'correo' => (string) $item->correo_institucional,
            'rol' => strtolower(trim((string) $item->rol)),
            'estado' => strtolower(trim((string) ($item->estado ?? 'activo'))),
            'facultad' => $item->facultad,
            'tiene_cuenta' => $item->user_id !== null,
        ])->values();

        return $this->jsonNoStore([
            'exito' => true,
            'data' => $datos,
            'meta' => [
                'current_page' => $paginador->currentPage(),
                'last_page' => $paginador->lastPage(),
                'per_page' => $paginador->perPage(),
                'total' => $paginador->total(),
            ],
        ], 200);
    }

    /**
     * Crea un registro en personal_administrativo (solo vicedecano) y registra auditoría.
     */
    public function storePersonal(Request $request): JsonResponse
    {
        if ($error = $this->verificarAccesoVicedecano($request)) {
            return $error;
        }

        $actorId = $this->obtenerUsuarioIdJwt($request);
        $validacion = $this->personalService->validarYNormalizar(
            $request->only(['nombres', 'apellidos', 'correo', 'rol', 'estado', 'facultad', 'titulo']),
            exigirUnicidadPersonal: true
        );

        if (! $validacion['ok']) {
            return $this->jsonNoStore([
                'exito' => false,
                'mensaje' => $validacion['mensaje'] ?? 'Datos inválidos.',
                'errores' => $validacion['errores'] ?? [],
            ], 422);
        }

        $datos = $validacion['datos'];
        $personal = DB::transaction(function () use ($datos, $actorId, $request): PersonalAdministrativo {
            $creado = $this->personalService->guardarPersonal($datos, existente: null, sincronizarCuentaUsuario: true);

            AuditoriaUsuario::create([
                'actor_user_id' => $actorId,
                'objetivo_user_id' => $creado->user_id,
                'objetivo_personal_id' => $creado->id,
                'accion' => 'crear_personal',
                'valor_anterior' => null,
                'valor_nuevo' => [
                    'correo' => $creado->correo_institucional,
                    'rol' => $creado->rol,
                    'estado' => $creado->estado,
                    'facultad' => $creado->facultad,
                    'titulo' => $creado->titulo,
                ],
                'motivo' => null,
                'ip' => $request->ip(),
                'created_at' => now(),
            ]);

            return $creado;
        });

        return $this->jsonNoStore([
            'exito' => true,
            'mensaje' => 'Personal administrativo registrado correctamente.',
            'data' => [
                'id' => (int) $personal->id,
                'user_id' => $personal->user_id !== null ? (int) $personal->user_id : null,
                'titulo' => $personal->titulo,
                'nombres' => $personal->nombres,
                'apellidos' => $personal->apellidos,
                'correo' => $personal->correo_institucional,
                'rol' => $personal->rol,
                'estado' => $personal->estado,
                'facultad' => $personal->facultad,
            ],
        ], 201);
    }

    /**
     * Actualiza un miembro de personal_administrativo (solo vicedecano) y registra auditoría.
     */
    public function updatePersonal(Request $request, int $id): JsonResponse
    {
        if ($error = $this->verificarAccesoVicedecano($request)) {
            return $error;
        }

        $actorId = $this->obtenerUsuarioIdJwt($request);
        $existente = PersonalAdministrativo::find($id);
        if ($existente === null) {
            return $this->jsonNoStore(['exito' => false, 'mensaje' => 'Personal administrativo no encontrado.'], 404);
        }

        $entrada = array_merge([
            'nombres' => $existente->nombres,
            'apellidos' => $existente->apellidos,
            'correo' => $existente->correo_institucional,
            'rol' => $existente->rol,
            'estado' => $existente->estado,
            'facultad' => $existente->facultad,
            'titulo' => $existente->titulo,
        ], $request->only(['nombres', 'apellidos', 'correo', 'rol', 'estado', 'facultad', 'titulo']));

        $validacion = $this->personalService->validarYNormalizar(
            $entrada,
            exigirUnicidadPersonal: true,
            ignorarPersonalId: (int) $existente->id
        );

        if (! $validacion['ok']) {
            return $this->jsonNoStore([
                'exito' => false,
                'mensaje' => $validacion['mensaje'] ?? 'Datos inválidos.',
                'errores' => $validacion['errores'] ?? [],
            ], 422);
        }

        $datos = $validacion['datos'];
        $resultado = DB::transaction(function () use ($existente, $datos, $actorId, $request): array {
            $registro = PersonalAdministrativo::whereKey($existente->id)->lockForUpdate()->first();
            $eraVicedecanoActivo = strtolower(trim((string) $registro->rol)) === 'vice_decano'
                && strtolower(trim((string) $registro->estado)) === 'activo';
            $dejaDeSerVicedecanoActivo = $datos['rol'] !== 'vice_decano' || $datos['estado'] !== 'activo';

            if ($eraVicedecanoActivo && $dejaDeSerVicedecanoActivo) {
                if ((int) ($registro->user_id ?? 0) === (int) $actorId) {
                    return [
                        'status' => 422,
                        'payload' => [
                            'exito' => false,
                            'mensaje' => 'No puedes desactivar ni cambiar tu propio rol de vicedecano.',
                            'errores' => ['estado' => ['No puedes desactivar ni cambiar tu propio rol de vicedecano.']],
                        ],
                    ];
                }

                if (! $this->personalService->existeOtroVicedecanoActivo(
                    excluirUserId: (int) ($registro->user_id ?? 0),
                    excluirPersonalId: (int) $registro->id
                )) {
                    return [
                        'status' => 422,
                        'payload' => [
                            'exito' => false,
                            'mensaje' => 'No puedes dejar el sistema sin ningún vicedecano activo.',
                            'errores' => ['rol' => ['Debe permanecer al menos un vicedecano activo en el sistema.']],
                        ],
                    ];
                }
            }

            $anterior = [
                'nombres' => $registro->nombres,
                'apellidos' => $registro->apellidos,
                'correo' => $registro->correo_institucional,
                'rol' => $registro->rol,
                'estado' => $registro->estado,
                'facultad' => $registro->facultad,
                'titulo' => $registro->titulo,
            ];

            $actualizado = $this->personalService->guardarPersonal($datos, $registro, sincronizarCuentaUsuario: true);

            AuditoriaUsuario::create([
                'actor_user_id' => $actorId,
                'objetivo_user_id' => $actualizado->user_id,
                'objetivo_personal_id' => $actualizado->id,
                'accion' => 'actualizar_personal',
                'valor_anterior' => $anterior,
                'valor_nuevo' => [
                    'nombres' => $actualizado->nombres,
                    'apellidos' => $actualizado->apellidos,
                    'correo' => $actualizado->correo_institucional,
                    'rol' => $actualizado->rol,
                    'estado' => $actualizado->estado,
                    'facultad' => $actualizado->facultad,
                    'titulo' => $actualizado->titulo,
                ],
                'motivo' => null,
                'ip' => $request->ip(),
                'created_at' => now(),
            ]);

            return [
                'status' => 200,
                'payload' => [
                    'exito' => true,
                    'mensaje' => 'Personal administrativo actualizado correctamente.',
                    'data' => [
                        'id' => (int) $actualizado->id,
                        'user_id' => $actualizado->user_id !== null ? (int) $actualizado->user_id : null,
                        'titulo' => $actualizado->titulo,
                        'nombres' => $actualizado->nombres,
                        'apellidos' => $actualizado->apellidos,
                        'correo' => $actualizado->correo_institucional,
                        'rol' => $actualizado->rol,
                        'estado' => $actualizado->estado,
                        'facultad' => $actualizado->facultad,
                    ],
                ],
            ];
        });

        return $this->jsonNoStore($resultado['payload'], $resultado['status']);
    }

    private function verificarAccesoVicedecano(Request $request): ?JsonResponse
    {
        if (! $this->esAdminOVicedecano($request)) {
            return $this->jsonNoStore([
                'exito' => false,
                'mensaje' => 'No tienes permiso para acceder a la gestión de usuarios.',
            ], 403);
        }

        return null;
    }

    private function construirPatronLike(string $termino): string
    {
        $escapado = str_replace(
            ['!', '%', '_'],
            ['!!', '!%', '!_'],
            mb_strtolower($termino, 'UTF-8')
        );

        return "%{$escapado}%";
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function jsonNoStore(array $payload, int $status): JsonResponse
    {
        return response()
            ->json($payload, $status)
            ->header('Cache-Control', 'no-store');
    }
}
