<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Http\Requests\EnviarCodigoRequest;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegistroRequest;
use App\Http\Requests\RestablecerContrasenaRequest;
use App\Http\Requests\VerificarCodigoRequest;
use App\Models\Estudiante;
use App\Models\User;
use App\Services\AccesoInstitucionalService;
use App\Services\JwtService;

class AuthController extends Controller
{
    /**
     * Endpoint de Inicio de Sesión (Protegido contra enumeración de usuarios / phishing)
     * POST /api/auth/login
     */
    public function login(LoginRequest $request)
    {
        $correo = AccesoInstitucionalService::normalizarCorreo($request->correo);
        $contrasena = $request->contrasena;

        // 1. Validar dominio institucional obligatorio @ugb.edu.sv
        if (!AccesoInstitucionalService::esCorreoInstitucional($correo)) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'El correo debe pertenecer al dominio institucional (@ugb.edu.sv).'
            ], 422);
        }

        // 2. Buscar el usuario en la tabla 'users' sin distinguir mayúsculas ni espacios
        $user = User::whereRaw('LOWER(TRIM(correo_institucional)) = ?', [$correo])->first();

        if ($user === null) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'No se encontró ninguna cuenta registrada con este correo institucional.'
            ], 404);
        }

        if (!Hash::check($contrasena, $user->password)) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'Correo o contraseña incorrectos. Intentalo de nuevo.'
            ], 401);
        }

        // 3. Validar estado activo, rol permitido y padrón institucional (sincronizando rol desde padrón)
        $acceso = AccesoInstitucionalService::validarAccesoActivo($user, true);
        if (!$acceso['permitido']) {
            return response()->json([
                'status' => 'error',
                'codigo' => $acceso['codigo'],
                'mensaje' => $acceso['mensaje'],
            ], $acceso['status']);
        }

        $personal = $acceso['personal'];
        $rolNormalizado = $acceso['rol'];

        // Generar token JWT firmado con expiración para autenticación en cliente
        $token = JwtService::generarToken($user);

        $usuarioData = [
            'id' => $user->id,
            'nombres' => $user->nombres,
            'apellidos' => $user->apellidos,
            'correo' => $user->correo_institucional,
            'rol' => $user->rol,
        ];

        // Si es un estudiante, enriquecer los datos con su información del padrón de estudiantes
        if (in_array($rolNormalizado, AccesoInstitucionalService::ROLES_ESTUDIANTE, true) && $user->estudiante) {
            $usuarioData['codigo_estudiante'] = $user->estudiante->codigo_estudiante;
            $usuarioData['carrera'] = $user->estudiante->carrera;
        }

        if ($personal !== null) {
            $usuarioData['cargo'] = $rolNormalizado;
        }

        // Rutas sugeridas para redirección en frontend
        $rutas = [
            'estudiante' => '/pasante',
            'pasante' => '/pasante',
            'supervisor' => '/supervisor',
            'vice_decano' => '/vicedecano'
        ];

        return response()->json([
            'status' => 'success',
            'mensaje' => 'Inicio de sesión exitoso.',
            'token' => $token,
            'usuario' => $usuarioData,
            'redireccion' => $rutas[$rolNormalizado]
        ], 200);
    }

    /**
     * Endpoint de Registro con la Entidad User
     * POST /api/auth/registro
     */
    public function registro(RegistroRequest $request)
    {
        // 1. Sanitización de entradas
        $nombres = trim(preg_replace('/\s+/', ' ', $request->nombres));
        $apellidos = trim(preg_replace('/\s+/', ' ', $request->apellidos));
        $correo = AccesoInstitucionalService::normalizarCorreo($request->correo);
        $contrasena = $request->contrasena;

        // 2. Validar dominio obligatorio exacto @ugb.edu.sv
        if (!AccesoInstitucionalService::esCorreoInstitucional($correo)) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'El correo debe pertenecer al dominio institucional (@ugb.edu.sv).'
            ], 422);
        }

        // 3. Comprobar que no exista ya registrado en users
        if (User::whereRaw('LOWER(TRIM(correo_institucional)) = ?', [$correo])->exists()) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'No es posible procesar el registro: este correo ya se encuentra registrado.'
            ], 422);
        }

        // 4. Verificación obligatoria contra el padrón en la BD (estudiantes o personal)
        $codigoEst = explode('@', $correo)[0];
        $estudiante = Estudiante::whereRaw('LOWER(TRIM(correo_secundario)) = ?', [$correo])
            ->orWhereRaw('LOWER(TRIM(correo_principal)) = ?', [$correo])
            ->orWhereRaw('LOWER(TRIM(codigo_estudiante)) = ?', [$codigoEst])
            ->first();

        $personal = null;
        if ($estudiante === null) {
            $personal = AccesoInstitucionalService::buscarPersonalPorCorreo($correo);
        }

        if ($estudiante === null && $personal === null) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'No se puede crear la cuenta: el correo no fue encontrado en la base de datos de la universidad.'
            ], 400);
        }

        if ($estudiante && !$estudiante->es_estudiante_activo) {
            return response()->json([
                'status' => 'error',
                'mensaje' => 'El usuario asociado a este correo no se encuentra en estado activo en el sistema académico.'
            ], 403);
        }

        $rolPersonal = null;
        if ($personal !== null) {
            if (!AccesoInstitucionalService::esPersonalActivo($personal)) {
                return response()->json([
                    'status' => 'error',
                    'mensaje' => 'El personal administrativo asociado a este correo no se encuentra activo en el sistema.'
                ], 403);
            }

            $rolPersonal = AccesoInstitucionalService::resolverRolAdministrativoValido($personal);
            if ($rolPersonal === null) {
                return response()->json([
                    'status' => 'error',
                    'mensaje' => 'El personal administrativo asociado a este correo no tiene un rol válido.'
                ], 403);
            }
        }

        // 5. Determinación de rol inicial (solo estudiante, supervisor o vice_decano)
        $rol = $personal !== null ? $rolPersonal : 'estudiante';

        // 6. Transacción atómica corta: crear cuenta y vincular personal_administrativo
        DB::beginTransaction();

        try {
            $user = User::create([
                'nombres' => $nombres,
                'apellidos' => $apellidos,
                'correo_institucional' => $correo,
                'password' => $contrasena, // Cast automático a hashed en el modelo User
                'rol' => $rol,
                'estado' => 'activo',
            ]);

            if ($personal !== null) {
                $personal->user_id = $user->id;
                $personal->save();
            }

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();

            Log::error('Error en registro de usuario: ' . $e->getMessage(), [
                'correo' => $correo,
                'exception' => $e->getTraceAsString()
            ]);

            return response()->json([
                'status' => 'error',
                'mensaje' => 'No fue posible completar el registro en este momento. Por favor intente más tarde.'
            ], 500);
        }

        // Notificación de bienvenida fuera de la transacción
        try {
            \App\Models\Notificacion::crearNotificacion(
                $user->id,
                'Bienvenido a Génesis Profesional',
                'Tu cuenta ha sido creada exitosamente. Completa tu perfil profesional para dar inicio a tu proceso de pasantías.',
                [
                    'tipo' => 'general',
                    'origen_tipo' => 'sistema',
                    'remitente_nombre' => 'Notificaciones',
                ]
            );
        } catch (\Throwable $notifEx) {
            Log::warning('No se pudo generar notificación inicial de bienvenida: ' . $notifEx->getMessage());
        }

        $usuarioData = [
            'id' => $user->id,
            'nombres' => $user->nombres,
            'apellidos' => $user->apellidos,
            'correo' => $user->correo_institucional,
            'rol' => $user->rol,
        ];

        if ($estudiante !== null) {
            $usuarioData['codigo_estudiante'] = $estudiante->codigo_estudiante;
            $usuarioData['carrera'] = $estudiante->carrera;
        }

        return response()->json([
            'status' => 'success',
            'mensaje' => 'Usuario registrado exitosamente. Ahora puedes iniciar sesión con tus credenciales.',
            'usuario' => $usuarioData
        ], 201);
    }

    /**
     * Endpoint para comprobación rápida de disponibilidad del correo institucional
     * POST /api/auth/verificar-correo
     */
    public function verificarCorreo(Request $request)
    {
        $request->validate([
            'correo' => 'required|email|max:100'
        ], [
            'correo.required' => 'El correo institucional es obligatorio.',
            'correo.email' => 'El formato del correo institucional es inválido.'
        ]);

        $correo = AccesoInstitucionalService::normalizarCorreo($request->correo);

        // 1. Validar dominio obligatorio exacto @ugb.edu.sv
        if (!AccesoInstitucionalService::esCorreoInstitucional($correo)) {
            return response()->json([
                'status' => 'error',
                'disponible' => false,
                'mensaje' => 'El correo debe pertenecer al dominio institucional (@ugb.edu.sv).'
            ], 422);
        }

        // 2. Verificar si ya existe una cuenta de usuario con este correo
        $existe = User::whereRaw('LOWER(TRIM(correo_institucional)) = ?', [$correo])->exists();
        if ($existe === true) {
            return response()->json([
                'status' => 'error',
                'disponible' => false,
                'mensaje' => 'Correo institucional ya registrado'
            ], 422);
        }

        // 3. Verificación OBLIGATORIA en la base de datos (padrón de estudiantes o personal)
        $codigoEst = explode('@', $correo)[0];
        $estudiante = Estudiante::whereRaw('LOWER(TRIM(correo_secundario)) = ?', [$correo])
            ->orWhereRaw('LOWER(TRIM(correo_principal)) = ?', [$correo])
            ->orWhereRaw('LOWER(TRIM(codigo_estudiante)) = ?', [$codigoEst])
            ->first();

        $personal = null;
        if ($estudiante === null) {
            $personal = AccesoInstitucionalService::buscarPersonalPorCorreo($correo);
        }

        if ($estudiante === null && $personal === null) {
            return response()->json([
                'status' => 'error',
                'disponible' => false,
                'mensaje' => 'El correo no se encuentra registrado en el padrón de la base de datos de la universidad.'
            ], 422);
        }

        if ($estudiante && !$estudiante->es_estudiante_activo) {
            return response()->json([
                'status' => 'error',
                'disponible' => false,
                'mensaje' => 'El estudiante asociado a este correo no se encuentra en estado activo en la universidad.'
            ], 422);
        }

        if ($personal !== null && (!AccesoInstitucionalService::esPersonalActivo($personal) || AccesoInstitucionalService::resolverRolAdministrativoValido($personal) === null)) {
            return response()->json([
                'status' => 'error',
                'disponible' => false,
                'mensaje' => 'El personal administrativo asociado a este correo no se encuentra activo.'
            ], 422);
        }

        return response()->json([
            'status' => 'success',
            'disponible' => true,
            'mensaje' => 'Correo institucional disponible y verificado en la base de datos'
        ], 200);
    }

    public function verificarCorreoRecuperacion(Request $request)
    {
        return app(RecuperacionPasswordController::class)->verificarCorreoRecuperacion($request);
    }

    public function enviarCodigo(EnviarCodigoRequest $request)
    {
        return app(RecuperacionPasswordController::class)->enviarCodigo($request);
    }

    public function verificarCodigo(VerificarCodigoRequest $request)
    {
        return app(RecuperacionPasswordController::class)->verificarCodigo($request);
    }

    public function recuperar(RestablecerContrasenaRequest $request)
    {
        return app(RecuperacionPasswordController::class)->recuperar($request);
    }

    /**
     * Endpoint para cerrar sesión e invalidar/destruir el token JWT en el servidor
     * POST /api/auth/logout
     */
    public function logout(Request $request)
    {
        $token = $request->bearerToken();
        $revocado = $token ? JwtService::invalidarToken($token) : true;
        $mensaje = $revocado
            ? 'Sesión cerrada correctamente y token destruido.'
            : 'Sesión cerrada en el cliente, pero no fue posible registrar el token en la lista negra del servidor.';

        return response()->json([
            'status' => 'success',
            'mensaje' => $mensaje,
            'revocado' => $revocado,
        ], 200);
    }
}


