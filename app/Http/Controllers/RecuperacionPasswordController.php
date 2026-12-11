<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Http\Requests\EnviarCodigoRequest;
use App\Http\Requests\VerificarCodigoRequest;
use App\Http\Requests\RestablecerContrasenaRequest;
use App\Models\User;
use App\Models\CodigoRecuperacion;
use App\Services\BrevoMailService;
use App\Services\JwtService;

class RecuperacionPasswordController extends Controller
{
    /**
     * Endpoint para comprobación en tiempo real de existencia de cuenta para recuperación
     * POST /api/auth/verificar-correo-recuperacion
     */
    public function verificarCorreoRecuperacion(Request $request)
    {
        $request->validate([
            'correo' => [
                'required',
                'string',
                'email',
                'max:100',
                'regex:/^[a-zA-Z0-9._%+-]+@ugb\.edu\.sv$/i',
            ],
        ], [
            'correo.required' => 'El correo institucional es obligatorio.',
            'correo.email' => 'El formato del correo institucional es inválido.',
            'correo.regex' => 'El correo debe pertenecer al dominio institucional (@ugb.edu.sv).',
        ]);

        $correo = strtolower(trim($request->correo));
        $user = User::whereRaw('LOWER(TRIM(correo_institucional)) = ?', [$correo])->first();

        if ($user === null) {
            return response()->json([
                'status' => 'error',
                'existe' => false,
                'mensaje' => 'No se encontró ninguna cuenta asociada a este correo institucional.'
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'existe' => true,
            'mensaje' => 'Cuenta encontrada.'
        ], 200);
    }

    /**
     * Endpoint para solicitar código de recuperación de contraseña (6 dígitos vía SMTP)
     * POST /api/auth/enviar-codigo
     */
    public function enviarCodigo(EnviarCodigoRequest $request)
    {
        $correo = strtolower(trim($request->correo));

        // 1. Buscar que el usuario exista en la tabla users (sin distinguir mayúsculas ni espacios)
        $user = User::whereRaw('LOWER(TRIM(correo_institucional)) = ?', [$correo])->first();
        if ($user === null) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'No se encontró ninguna cuenta asociada a este correo institucional.'
            ], 404);
        }

        // 2. Generar código de 6 dígitos hasheado con 1 minuto y 30 segundos de vigencia (90 segundos)
        $generado = CodigoRecuperacion::generarParaCorreo($correo, 'recuperacion');

        // 3. Enviar correo (en local va al log, en otros entornos vía Brevo/SMTP)
        $envio = BrevoMailService::enviarCodigoRecuperacion($correo, $user->nombres, $generado['codigo_plano']);

        // 4. Enmascarar el correo según maqueta de interfaz (ej. us***********)
        $partes = explode('@', $correo);
        $prefijo = $partes[0];
        $longitudPrefijo = strlen($prefijo);
        $enmascarado = substr($prefijo, 0, 2) . str_repeat('*', max($longitudPrefijo - 2, 8));

        $respuesta = [
            'status' => 'success',
            'mensaje' => 'Se ha enviado un código de verificación a tu correo electrónico.',
            'correo_enmascarado' => $enmascarado,
            'tiempo_expiracion_segundos' => CodigoRecuperacion::SEGUNDOS_VIGENCIA,
        ];

        if (!$envio['exito']) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'No fue posible enviar el código de verificación al correo ingresado. Por favor, intente más tarde.'
            ], 500);
        }

        return response()->json($respuesta, 200);
    }

    /**
     * Endpoint para verificar el código de 6 dígitos ingresado
     * POST /api/auth/verificar-codigo
     */
    public function verificarCodigo(VerificarCodigoRequest $request)
    {
        $correo = strtolower(trim($request->correo));
        $codigoIngresado = trim($request->codigo);

        $evaluacion = CodigoRecuperacion::verificarCodigoAtomico($correo, $codigoIngresado, 'recuperacion');

        if (!$evaluacion['valido']) {
            $mensaje = $evaluacion['motivo'] === 'incorrecto'
                ? 'Código de verificación incorrecto. Inténtalo de nuevo.'
                : 'El código de verificación ha expirado, superó el límite de intentos o no es válido. Solicita un nuevo código.';

            return response()->json([
                'status' => 'error',
                'valido' => false,
                'mensaje' => $mensaje,
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'valido' => true,
            'mensaje' => 'Código de verificación confirmado con éxito.'
        ], 200);
    }

    /**
     * Endpoint para restablecer la contraseña tras validar el código
     * POST /api/auth/recuperar
     */
    public function recuperar(RestablecerContrasenaRequest $request)
    {
        $correo = strtolower(trim($request->correo));
        $codigo = trim($request->codigo);
        $nuevaContrasena = $request->contrasena;

        // 1. Verificar validez del código (registra fallo de forma atómica si no coincide)
        $evaluacion = CodigoRecuperacion::verificarCodigoAtomico($correo, $codigo, 'recuperacion');

        if (!$evaluacion['valido']) {
            $mensaje = $evaluacion['motivo'] === 'incorrecto'
                ? 'Código de verificación incorrecto. Inténtalo de nuevo.'
                : 'El código de verificación ha expirado, superó el límite de intentos o ya fue utilizado.';

            return response()->json([
                'status' => 'error',
                'mensaje' => $mensaje,
            ], 422);
        }

        // 2. Buscar usuario (sin distinguir mayúsculas ni espacios)
        $user = User::whereRaw('LOWER(TRIM(correo_institucional)) = ?', [$correo])->first();
        if ($user === null) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'No se encontró la cuenta de usuario especificada.'
            ], 404);
        }

        // 3. Consumir el código, actualizar contraseña y registrar password_cambiada_at en una transacción
        $consumido = DB::transaction(function () use ($evaluacion, $correo, $user, $nuevaContrasena) {
            $ok = CodigoRecuperacion::consumirBloqueado($evaluacion['registro']->id, $correo, 'recuperacion');
            if (!$ok) {
                return false;
            }

            $user->password = $nuevaContrasena;
            $user->password_cambiada_at = now();
            $user->save();

            return true;
        });

        if (!$consumido) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'El código de verificación ha expirado o ya fue utilizado.'
            ], 422);
        }

        $tokenNuevo = JwtService::generarToken($user->fresh());

        return response()->json([
            'status' => 'success',
            'mensaje' => 'Tu contraseña ha sido restablecida exitosamente. Ahora puedes iniciar sesión con tu nueva contraseña.',
            'token' => $tokenNuevo,
        ], 200);
    }
}

