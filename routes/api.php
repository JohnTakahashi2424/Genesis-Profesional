<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\AyudaController;
use App\Http\Controllers\CvController;
use App\Http\Controllers\FotoPerfilController;
use App\Http\Controllers\GestionUsuariosController;
use App\Http\Controllers\HistorialProgresoController;
use App\Http\Controllers\InformeFinalController;
use App\Http\Controllers\NotificacionController;
use App\Http\Controllers\PasantiaController;
use App\Http\Controllers\PortafolioController;
use App\Http\Controllers\RecuperacionPasswordController;
use App\Http\Controllers\ReporteController;
use App\Http\Controllers\ServirArchivosController;
use App\Http\Controllers\SupervisionController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Rutas de la API (Genesis Profesional)
|--------------------------------------------------------------------------
|
| Todas las rutas definidas aquí son cargadas automáticamente por Laravel
| bajo el prefijo '/api' y aplican el grupo de middleware 'api' (stateless).
|
*/

Route::prefix('auth')->group(function () {
    // Registro de usuarios comprobando padrón de estudiantes y personal activo
    Route::post('/registro', [AuthController::class, 'registro'])
        ->name('api.auth.registro');

    // Verificación preliminar de correo institucional
    Route::post('/verificar-correo', [AuthController::class, 'verificarCorreo'])
        ->middleware('throttle:auth-verificar-correo')
        ->name('api.auth.verificar_correo');

    // Inicio de sesión con protección contra enumeración y fuerza bruta
    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:auth-login')
        ->name('api.auth.login');

    // Verificación preliminar de correo para recuperación
    Route::post('/verificar-correo-recuperacion', [RecuperacionPasswordController::class, 'verificarCorreoRecuperacion'])
        ->middleware('throttle:auth-verificar-correo')
        ->name('api.auth.verificar_correo_recuperacion');

    // Recuperación de contraseña: envío de código
    Route::post('/enviar-codigo', [RecuperacionPasswordController::class, 'enviarCodigo'])
        ->middleware('throttle:auth-enviar-codigo')
        ->name('api.auth.enviar_codigo');

    // Recuperación de contraseña: comprobación del código de 6 dígitos
    Route::post('/verificar-codigo', [RecuperacionPasswordController::class, 'verificarCodigo'])
        ->middleware('throttle:auth-codigo-accion')
        ->name('api.auth.verificar_codigo');

    // Recuperación de contraseña: cambio seguro de contraseña
    Route::post('/recuperar', [RecuperacionPasswordController::class, 'recuperar'])
        ->middleware('throttle:auth-codigo-accion')
        ->name('api.auth.recuperar');
});

// Ayuda pública previa al inicio de sesión (solo artículos públicos activos)
Route::get('/ayuda/publica', [AyudaController::class, 'publica'])
    ->middleware('throttle:ayuda-publica')
    ->name('api.ayuda.publica');

// Rutas protegidas mediante autenticación JWT
Route::middleware('jwt.auth')->group(function () {
    // Cierre de sesión y destrucción de token
    Route::post('/auth/logout', [AuthController::class, 'logout'])->name('api.auth.logout');

    // Rutas de Pasantías
    Route::get('/pasante/estado', [PasantiaController::class, 'obtenerEstado'])->name('api.pasante.estado');

    // Foto de perfil de usuario (almacenada en PostgreSQL / tabla fotos_perfil)
    Route::prefix('perfil/foto')->group(function () {
        Route::post('/', [FotoPerfilController::class, 'store'])
            ->middleware('throttle:perfil-foto-subida')
            ->name('api.perfil.foto.store');
        Route::delete('/', [FotoPerfilController::class, 'destroy'])
            ->name('api.perfil.foto.destroy');
        Route::get('/{userId}', [FotoPerfilController::class, 'show'])
            ->name('api.perfil.foto.show');
    });

    // Rutas del Módulo de Portafolio
    Route::prefix('portafolio')->group(function () {
        Route::get('/', [PortafolioController::class, 'index'])->name('api.portafolio.index');
        Route::post('/', [PortafolioController::class, 'store'])->name('api.portafolio.store');
        Route::put('/{id}', [PortafolioController::class, 'update'])->name('api.portafolio.update');
        Route::delete('/{id}', [PortafolioController::class, 'destroy'])->name('api.portafolio.destroy');
        Route::get('/obtener/{usuarioId}', [PortafolioController::class, 'obtener'])->name('api.portafolio.obtener');
        Route::post('/guardar', [PortafolioController::class, 'guardar'])->name('api.portafolio.guardar');
    });

    // Rutas del Módulo de Curriculum Vitae (CV)
    Route::prefix('cv')->group(function () {
        Route::post('/guardar', [CvController::class, 'guardar'])->name('api.cv.guardar');
        Route::get('/obtener/{usuarioId}', [CvController::class, 'obtener'])->name('api.cv.obtener');
        Route::delete('/eliminar/{cvId}', [CvController::class, 'eliminar'])->name('api.cv.eliminar');
    });

    // Rutas del Módulo de Reportes e Informes
    Route::prefix('reportes')->group(function () {
        Route::get('/', [ReporteController::class, 'index'])->name('api.reportes.index');
        Route::get('/formulario-inicial', [ReporteController::class, 'formularioInicial'])->name('api.reportes.formulario_inicial');
        Route::get('/{id}', [ReporteController::class, 'show'])->name('api.reportes.show');
        Route::post('/', [ReporteController::class, 'store'])->name('api.reportes.store');
        Route::put('/{id}', [ReporteController::class, 'update'])->name('api.reportes.update');
        Route::delete('/{id}', [ReporteController::class, 'destroy'])->name('api.reportes.destroy');
        Route::patch('/{id}/estado', [ReporteController::class, 'cambiarEstado'])->name('api.reportes.cambiar_estado');
    });

    // Rutas del Módulo de Historial de Progreso
    Route::prefix('historial-progreso')->group(function () {
        Route::get('/', [HistorialProgresoController::class, 'index'])->name('api.historial.index');
        Route::post('/', [HistorialProgresoController::class, 'store'])->name('api.historial.store');
        Route::delete('/{id}', [HistorialProgresoController::class, 'destroy'])->name('api.historial.destroy');
    });

    // Rutas del Módulo de Notificaciones
    Route::prefix('notificaciones')->group(function () {
        Route::get('/contador', [NotificacionController::class, 'contador'])->name('api.notificaciones.contador_auth');
        Route::get('/', [NotificacionController::class, 'index'])->name('api.notificaciones.index');
        Route::post('/', [NotificacionController::class, 'store'])->name('api.notificaciones.store');
        Route::patch('/{id}/leer', [NotificacionController::class, 'marcarLeida'])->name('api.notificaciones.leer');
        Route::post('/marcar-todas-leidas', [NotificacionController::class, 'marcarTodasLeidas'])->name('api.notificaciones.marcar_todas');
        Route::delete('/{id}', [NotificacionController::class, 'destroy'])->name('api.notificaciones.destroy');
    });

    // Rutas del Módulo de Informe Final (con presupuesto dinámico y reportes adjuntos)
    Route::prefix('informes-finales')->group(function () {
        Route::get('/', [InformeFinalController::class, 'index'])->name('api.informes_finales.index');
        Route::get('/formulario-inicial', [InformeFinalController::class, 'formularioInicial'])->name('api.informes_finales.formulario_inicial');
        Route::get('/{id}', [InformeFinalController::class, 'show'])->name('api.informes_finales.show');
        Route::post('/', [InformeFinalController::class, 'store'])->name('api.informes_finales.store');
        Route::put('/{id}', [InformeFinalController::class, 'update'])->name('api.informes_finales.update');
        Route::post('/{id}', [InformeFinalController::class, 'update'])->name('api.informes_finales.update_post');
        Route::delete('/{id}', [InformeFinalController::class, 'destroy'])->name('api.informes_finales.destroy');
        Route::patch('/{id}/estado', [InformeFinalController::class, 'cambiarEstado'])->name('api.informes_finales.cambiar_estado');
    });

    // Rutas del Panel de Supervisión y Asignación por Vicedecanato
    Route::prefix('supervision')->group(function () {
        Route::get('/resumen', [SupervisionController::class, 'resumen'])->name('api.supervision.resumen');
        Route::get('/catalogos', [SupervisionController::class, 'catalogos'])->name('api.supervision.catalogos');
        Route::get('/estudiantes', [SupervisionController::class, 'estudiantes'])->name('api.supervision.estudiantes');
        Route::get('/estudiantes/{pasanteId}/foto', [SupervisionController::class, 'fotoEstudiante'])->name('api.supervision.estudiantes.foto');
        Route::get('/estudiantes/{pasanteId}', [SupervisionController::class, 'mostrarEstudiante'])->name('api.supervision.estudiantes.show');
        Route::patch('/estudiantes/{pasanteId}/estado', [SupervisionController::class, 'actualizarEstadoPasante'])->name('api.supervision.estudiantes.estado');
        Route::get('/progreso', [SupervisionController::class, 'progreso'])->name('api.supervision.progreso');
        Route::get('/reportes', [SupervisionController::class, 'reportes'])->name('api.supervision.reportes');
        Route::patch('/reportes/{id}/estado', [SupervisionController::class, 'cambiarEstadoReporte'])->name('api.supervision.reportes.estado');
        Route::patch('/informes-finales/{id}/estado', [SupervisionController::class, 'cambiarEstadoInformeFinal'])->name('api.supervision.informes_finales.estado');
        Route::get('/supervisores', [SupervisionController::class, 'supervisores'])->name('api.supervision.supervisores');
        Route::get('/empresas', [SupervisionController::class, 'empresas'])->name('api.supervision.empresas');
        Route::get('/pasantes-asignacion', [SupervisionController::class, 'pasantesParaAsignacion'])->name('api.supervision.pasantes_asignacion');
        Route::post('/asignar', [SupervisionController::class, 'asignar'])->name('api.supervision.asignar');
        Route::patch('/asignaciones/{pasanteId}', [SupervisionController::class, 'actualizarAsignacion'])->name('api.supervision.asignaciones.update');
        Route::delete('/asignaciones/{pasanteId}', [SupervisionController::class, 'desasignar'])->name('api.supervision.desasignar');
    });

    // Rutas del Módulo de Ayuda del Producto
    Route::prefix('ayuda')->group(function () {
        Route::get('/', [AyudaController::class, 'index'])
            ->middleware('throttle:ayuda-lectura')
            ->name('api.ayuda.index');
        Route::post('/{id}/valoracion', [AyudaController::class, 'valorar'])
            ->whereNumber('id')
            ->middleware('throttle:ayuda-valoracion')
            ->name('api.ayuda.valoracion');
    });

    // Rutas de Gestión de Usuarios y Personal Administrativo (solo Vicedecano)
    Route::prefix('gestion')->group(function () {
        Route::get('/usuarios', [GestionUsuariosController::class, 'usuarios'])
            ->middleware('throttle:gestion-usuarios-lectura')
            ->name('api.gestion.usuarios.index');
        Route::patch('/usuarios/{id}/estado', [GestionUsuariosController::class, 'cambiarEstadoUsuario'])
            ->whereNumber('id')
            ->middleware('throttle:gestion-usuarios-escritura')
            ->name('api.gestion.usuarios.estado');
        Route::get('/personal', [GestionUsuariosController::class, 'indexPersonal'])
            ->middleware('throttle:gestion-usuarios-lectura')
            ->name('api.gestion.personal.index');
        Route::post('/personal', [GestionUsuariosController::class, 'storePersonal'])
            ->middleware('throttle:gestion-usuarios-escritura')
            ->name('api.gestion.personal.store');
        Route::patch('/personal/{id}', [GestionUsuariosController::class, 'updatePersonal'])
            ->whereNumber('id')
            ->middleware('throttle:gestion-usuarios-escritura')
            ->name('api.gestion.personal.update');
    });
});

// Serving storage files cleanly via API with strict path traversal, extension and directory isolation
Route::get('/storage/{path}', [ServirArchivosController::class, 'storage'])
    ->where('path', '[A-Za-z0-9._\-/]+');

// Healthcheck endpoint para Render y monitoreo
Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'timestamp' => now()->toISOString(),
        'app' => config('app.name'),
    ]);
});
