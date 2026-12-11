<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use App\Models\Portafolio;
use Illuminate\Support\Facades\Log;

class PortafolioController extends Controller
{
    /**
     * Normaliza un enlace de portafolio anteponiendo https:// solo si no tiene esquema explícito ni prefijos inseguros.
     */
    private function normalizarLinkPortafolio(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $trimmed = trim($raw);
        if ($trimmed === '') {
            return '';
        }
        if (
            preg_match('/[\x00-\x1F\x7F]/', $trimmed)
            || preg_match('/^[a-z][a-z0-9+.-]*:/i', $trimmed)
            || str_starts_with($trimmed, '//')
            || str_starts_with($trimmed, '/')
            || str_starts_with($trimmed, '\\')
        ) {
            return $trimmed;
        }
        return 'https://' . $trimmed;
    }

    /**
     * Prepara los campos de enlace de la petición antes de validar con url:http,https.
     */
    private function prepararLinksParaValidacion(Request $request): void
    {
        $datos = [];
        if ($request->has('link') && is_string($request->input('link'))) {
            $datos['link'] = $this->normalizarLinkPortafolio($request->input('link'));
        }
        if ($request->has('link_portafolio') && is_string($request->input('link_portafolio'))) {
            $datos['link_portafolio'] = $this->normalizarLinkPortafolio($request->input('link_portafolio'));
        }
        if (!empty($datos)) {
            $request->merge($datos);
        }
    }

    /**
     * Obtener el ID del usuario autenticado exclusivamente desde el token JWT.
     */
    protected function getUserId(Request $request): ?int
    {
        return $this->obtenerUsuarioIdJwt($request);
    }

    /**
     * Listar todos los enlaces de portafolio del usuario autenticado
     * GET /api/portafolio
     */
    public function index(Request $request)
    {
        try {
            $userId = $this->getUserId($request);

            if ($userId === null) {
                return response()->json([
                    'status' => 'error',
                    'mensaje' => 'Usuario no autenticado o no especificado.',
                    'data' => []
                ], 401);
            }

            $portafolios = Portafolio::where('usuario_id', $userId)
                ->orderBy('id', 'asc')
                ->get();

            return response()->json([
                'status' => 'success',
                'data' => $portafolios
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Error al listar portafolios: ' . $e->getMessage(), [
                'usuario_id' => $this->getUserId($request)
            ]);

            return response()->json([
                'status' => 'error',
                'mensaje' => 'Error al obtener la lista de portafolios.',
                'data' => []
            ], 500);
        }
    }

    /**
     * Crear un nuevo enlace de portafolio para el usuario autenticado
     * POST /api/portafolio
     */
    public function store(Request $request)
    {
        $this->prepararLinksParaValidacion($request);

        $request->validate([
            'titulo' => 'required|string|max:255',
            'link' => 'nullable|string|url:http,https|max:500',
            'link_portafolio' => 'nullable|string|url:http,https|max:500',
        ]);

        try {
            $userId = $this->getUserId($request);

            if ($userId === null) {
                return response()->json([
                    'status' => 'error',
                    'mensaje' => 'Usuario no autenticado o no especificado.'
                ], 401);
            }

            $link = $request->filled('link') 
                ? trim($request->link) 
                : ($request->filled('link_portafolio') ? trim($request->link_portafolio) : '');

            if (empty($link)) {
                return response()->json([
                    'status' => 'error',
                    'mensaje' => 'El enlace del portafolio es obligatorio.'
                ], 422);
            }

            $portafolio = Portafolio::create([
                'usuario_id' => $userId,
                'titulo' => trim($request->titulo),
                'link_portafolio' => $link
            ]);

            return response()->json([
                'status' => 'success',
                'mensaje' => 'Enlace de portafolio agregado exitosamente.',
                'data' => $portafolio
            ], 201);
        } catch (\Throwable $e) {
            Log::error('Error al crear portafolio: ' . $e->getMessage(), [
                'request' => $request->all()
            ]);

            return response()->json([
                'status' => 'error',
                'mensaje' => 'No fue posible agregar el enlace de portafolio.'
            ], 500);
        }
    }

    /**
     * Actualizar un enlace de portafolio existente
     * PUT /api/portafolio/{id}
     */
    public function update(Request $request, $id)
    {
        $this->prepararLinksParaValidacion($request);

        $request->validate([
            'titulo' => 'required|string|max:255',
            'link' => 'nullable|string|url:http,https|max:500',
            'link_portafolio' => 'nullable|string|url:http,https|max:500',
        ]);

        try {
            $userId = $this->getUserId($request);
            if ($userId === null) {
                return $this->respuestaNoAutenticado('Usuario no autenticado.');
            }

            $portafolio = Portafolio::find($id);

            if ($portafolio === null) {
                return response()->json([
                    'status' => 'error',
                    'mensaje' => 'Enlace de portafolio no encontrado.'
                ], 404);
            }

            if ((int) $portafolio->usuario_id !== $userId) {
                return $this->respuestaNoAutorizado('No tienes permiso para modificar este enlace de portafolio.');
            }

            $link = $request->filled('link') 
                ? trim($request->link) 
                : ($request->filled('link_portafolio') ? trim($request->link_portafolio) : $portafolio->link_portafolio);

            $portafolio->update([
                'titulo' => trim($request->titulo),
                'link_portafolio' => $link
            ]);

            return response()->json([
                'status' => 'success',
                'mensaje' => 'Enlace de portafolio actualizado exitosamente.',
                'data' => $portafolio
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Error al actualizar portafolio: ' . $e->getMessage(), [
                'id' => $id,
                'request' => $request->all()
            ]);

            return response()->json([
                'status' => 'error',
                'mensaje' => 'No fue posible actualizar el enlace de portafolio.'
            ], 500);
        }
    }

    /**
     * Eliminar un enlace de portafolio
     * DELETE /api/portafolio/{id}
     */
    public function destroy(Request $request, $id)
    {
        try {
            $userId = $this->getUserId($request);
            if ($userId === null) {
                return $this->respuestaNoAutenticado('Usuario no autenticado.');
            }

            $portafolio = Portafolio::find($id);

            if ($portafolio === null) {
                return response()->json([
                    'status' => 'error',
                    'mensaje' => 'Enlace de portafolio no encontrado.'
                ], 404);
            }

            if ((int) $portafolio->usuario_id !== $userId) {
                return $this->respuestaNoAutorizado('No tienes permiso para eliminar este enlace de portafolio.');
            }

            $portafolio->delete();

            return response()->json([
                'status' => 'success',
                'mensaje' => 'Enlace de portafolio eliminado exitosamente.'
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Error al eliminar portafolio: ' . $e->getMessage(), [
                'id' => $id
            ]);

            return response()->json([
                'status' => 'error',
                'mensaje' => 'No fue posible eliminar el enlace de portafolio.'
            ], 500);
        }
    }

    /**
     * Métodos heredados para retrocompatibilidad
     * GET /api/portafolio/obtener/{usuarioId}
     */
    public function obtener(Request $request, $usuarioId)
    {
        $authUserId = $this->getUserId($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        $targetUsuarioId = (int) $usuarioId;
        if (!$this->puedeAccederARecurso($request, $targetUsuarioId)) {
            return $this->respuestaNoAutorizado('No tienes permiso para consultar el portafolio de otro usuario.');
        }

        try {
            $portafolio = Portafolio::where('usuario_id', $targetUsuarioId)->first();

            return response()->json([
                'status' => 'success',
                'link_portafolio' => $portafolio ? $portafolio->link_portafolio : null,
                'data' => $portafolio ? [$portafolio] : []
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Error al obtener portafolio: ' . $e->getMessage(), [
                'usuario_id' => $targetUsuarioId,
            ]);

            return response()->json([
                'status' => 'error',
                'mensaje' => 'Error al obtener el portafolio.',
                'link_portafolio' => null,
            ], 500);
        }
    }

    /**
     * Guardar o actualizar un portafolio de manera heredada
     * POST /api/portafolio/guardar
     */
    public function guardar(Request $request)
    {
        $authUserId = $this->getUserId($request);
        if ($authUserId === null) {
            return $this->respuestaNoAutenticado('Usuario no autenticado.');
        }

        $this->prepararLinksParaValidacion($request);

        $request->validate([
            'usuario_id' => 'nullable|integer',
            'link_portafolio' => 'nullable|string|url:http,https|max:500',
        ]);

        if ($request->filled('usuario_id') && (int) $request->input('usuario_id') !== $authUserId) {
            return $this->respuestaNoAutorizado('No tienes permiso para modificar el portafolio de otro usuario.');
        }

        try {
            $usuarioId = $authUserId;
            $link = $request->filled('link_portafolio') ? trim($request->link_portafolio) : null;
            $titulo = $request->input('titulo', 'My portafolio');

            $portafolio = Portafolio::where('usuario_id', $usuarioId)->first();

            if ($portafolio !== null) {
                $portafolio->update([
                    'titulo' => $titulo,
                    'link_portafolio' => $link
                ]);
            } else {
                $portafolio = Portafolio::create([
                    'usuario_id' => $usuarioId,
                    'titulo' => $titulo,
                    'link_portafolio' => $link
                ]);
            }

            return response()->json([
                'status' => 'success',
                'mensaje' => 'Link de portafolio guardado exitosamente.',
                'link_portafolio' => $portafolio->link_portafolio,
                'data' => $portafolio
            ], 200);
        } catch (\Throwable $e) {
            Log::error('Error al guardar portafolio: ' . $e->getMessage(), [
                'request' => $request->all(),
            ]);

            return response()->json([
                'status' => 'error',
                'mensaje' => 'No fue posible guardar el portafolio.',
            ], 500);
        }
    }
}
