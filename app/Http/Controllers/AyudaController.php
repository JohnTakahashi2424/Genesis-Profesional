<?php

namespace App\Http\Controllers;

use App\Models\AyudaArticulo;
use App\Models\AyudaValoracion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AyudaController extends Controller
{
    public const SECCIONES_PERMITIDAS = [
        'inicio',
        'perfil',
        'reportes',
        'historial',
        'panel',
        'estudiantes',
        'expediente',
        'asignar',
        'usuarios',
    ];

    private const MAX_RESULTADOS = 50;

    /**
     * Lista únicamente artículos marcados como públicos y activos para pantallas previas al login.
     */
    public function publica(): JsonResponse
    {
        $articulos = AyudaArticulo::query()
            ->where('activo', true)
            ->where('publico', true)
            ->orderBy('orden')
            ->orderBy('id')
            ->limit(self::MAX_RESULTADOS)
            ->get(['id', 'seccion', 'titulo', 'contenido', 'orden'])
            ->map(static fn (AyudaArticulo $articulo): array => [
                'id' => (int) $articulo->id,
                'seccion' => (string) $articulo->seccion,
                'titulo' => (string) $articulo->titulo,
                'contenido' => (string) $articulo->contenido,
                'orden' => (int) $articulo->orden,
            ])
            ->values();

        return $this->jsonNoStore([
            'data' => $articulos,
            'total' => $articulos->count(),
        ], 200);
    }

    /**
     * Lista los artículos activos de ayuda visibles para el rol del usuario autenticado.
     */
    public function index(Request $request): JsonResponse
    {
        $userId = $this->obtenerUsuarioIdJwt($request);
        if ($userId === null) {
            return $this->jsonNoStore(['mensaje' => 'Usuario no autenticado.'], 401);
        }

        $rolesVisibles = $this->resolverRolesVisibles($this->obtenerRolUsuarioJwt($request));
        if ($rolesVisibles === []) {
            return $this->jsonNoStore(['mensaje' => 'No tienes permiso para acceder a esta sección.'], 403);
        }

        $validador = Validator::make($request->query(), [
            'seccion' => 'nullable|string|in:'.implode(',', self::SECCIONES_PERMITIDAS),
            'search' => 'nullable|string|max:100',
        ]);

        if ($validador->fails()) {
            return $this->jsonNoStore([
                'mensaje' => 'Parámetros de búsqueda inválidos.',
                'errores' => $validador->errors(),
            ], 422);
        }

        $seccion = trim((string) ($request->query('seccion') ?? ''));
        $search = trim((string) ($request->query('search') ?? ''));

        $query = AyudaArticulo::query()
            ->where('activo', true)
            ->whereIn('rol', $rolesVisibles);

        if ($seccion !== '') {
            $query->where('seccion', $seccion);
        }

        if ($search !== '') {
            $terminoEscapado = str_replace(
                ['!', '%', '_'],
                ['!!', '!%', '!_'],
                mb_strtolower($search, 'UTF-8')
            );
            $patron = "%{$terminoEscapado}%";

            $query->where(function ($q) use ($patron): void {
                $q->whereRaw("LOWER(titulo) LIKE ? ESCAPE '!'", [$patron])
                    ->orWhereRaw("LOWER(contenido) LIKE ? ESCAPE '!'", [$patron]);
            });
        }

        $articulos = $query
            ->orderBy('orden')
            ->orderBy('id')
            ->limit(self::MAX_RESULTADOS)
            ->get();

        $valoracionesUsuario = AyudaValoracion::query()
            ->where('user_id', $userId)
            ->whereIn('articulo_id', $articulos->pluck('id'))
            ->pluck('util', 'articulo_id');

        $datos = $articulos->map(static function (AyudaArticulo $articulo) use ($valoracionesUsuario): array {
            $util = $valoracionesUsuario->has($articulo->id)
                ? (bool) $valoracionesUsuario->get($articulo->id)
                : null;

            return [
                'id' => (int) $articulo->id,
                'rol' => (string) $articulo->rol,
                'seccion' => (string) $articulo->seccion,
                'titulo' => (string) $articulo->titulo,
                'contenido' => (string) $articulo->contenido,
                'orden' => (int) $articulo->orden,
                'mi_valoracion' => $util,
            ];
        })->values();

        return $this->jsonNoStore([
            'data' => $datos,
            'total' => $datos->count(),
        ], 200);
    }

    /**
     * Registra o actualiza la valoración de utilidad de un artículo visible para el usuario.
     */
    public function valorar(Request $request, int $id): JsonResponse
    {
        $userId = $this->obtenerUsuarioIdJwt($request);
        if ($userId === null) {
            return $this->jsonNoStore(['mensaje' => 'Usuario no autenticado.'], 401);
        }

        $rolesVisibles = $this->resolverRolesVisibles($this->obtenerRolUsuarioJwt($request));
        if ($rolesVisibles === []) {
            return $this->jsonNoStore(['mensaje' => 'No tienes permiso para valorar artículos de ayuda.'], 403);
        }

        $validador = Validator::make($request->all(), [
            'util' => 'required|boolean',
        ]);

        if ($validador->fails()) {
            return $this->jsonNoStore([
                'mensaje' => 'Debes indicar si el artículo te fue útil.',
                'errores' => $validador->errors(),
            ], 422);
        }

        $articulo = AyudaArticulo::query()
            ->whereKey($id)
            ->where('activo', true)
            ->whereIn('rol', $rolesVisibles)
            ->first();

        if ($articulo === null) {
            return $this->jsonNoStore(['mensaje' => 'Artículo de ayuda no encontrado.'], 404);
        }

        $valoracion = AyudaValoracion::updateOrCreate(
            [
                'articulo_id' => $articulo->id,
                'user_id' => $userId,
            ],
            [
                'util' => (bool) $request->boolean('util'),
            ]
        );

        return $this->jsonNoStore([
            'mensaje' => 'Gracias por tu valoración.',
            'data' => [
                'articulo_id' => (int) $articulo->id,
                'util' => (bool) $valoracion->util,
            ],
        ], 200);
    }

    /**
     * Determina los roles de artículos visibles para el rol autenticado.
     *
     * @return list<string>
     */
    private function resolverRolesVisibles(string $rol): array
    {
        return match (strtolower(trim($rol))) {
            'estudiante' => ['estudiante', 'todos'],
            'supervisor' => ['supervisor', 'todos'],
            'vice_decano' => ['vice_decano', 'supervisor', 'todos'],
            default => [],
        };
    }

    /**
     * Construye una respuesta JSON sin caché en cliente/CDN.
     *
     * @param  array<string, mixed>  $payload
     */
    private function jsonNoStore(array $payload, int $status): JsonResponse
    {
        return response()
            ->json($payload, $status)
            ->header('Cache-Control', 'no-store');
    }
}
