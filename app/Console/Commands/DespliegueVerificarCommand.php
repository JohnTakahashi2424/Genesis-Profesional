<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DespliegueVerificarCommand extends Command
{
    protected $signature = 'despliegue:verificar';

    protected $description = 'Verifica integridad previa al despliegue en modo solo lectura (duplicados, índices inválidos, roles, padrón y correos).';

    public function handle(): int
    {
        $bloqueantes = 0;
        $schema = Schema::getFacadeRoot();

        $this->info('=== VERIFICACIÓN PREVIA AL DESPLIEGUE (SOLO LECTURA) ===');

        // 1. Duplicados que bloquearían migraciones únicas
        if ($schema->hasTable('pasantes') && $schema->hasColumn('pasantes', 'user_id')) {
            $dupPasantes = DB::select('SELECT user_id, COUNT(*) AS total FROM pasantes WHERE user_id IS NOT NULL GROUP BY user_id HAVING COUNT(*) > 1');
            $bloqueantes += $this->reportarConteo(
                'Duplicados en pasantes.user_id (bloquea pasantes_user_id_unique)',
                count($dupPasantes),
                true
            );
        } else {
            $this->reportarPendiente('Duplicados en pasantes.user_id', '2026_01_01_000004_create_pasantes_table');
        }

        if ($schema->hasTable('personal_administrativo') && $schema->hasColumn('personal_administrativo', 'user_id')) {
            $dupPersonal = DB::select('SELECT user_id, COUNT(*) AS total FROM personal_administrativo WHERE user_id IS NOT NULL GROUP BY user_id HAVING COUNT(*) > 1');
            $bloqueantes += $this->reportarConteo(
                'Duplicados en personal_administrativo.user_id (bloquea personal_administrativo_user_id_unique)',
                count($dupPersonal),
                true
            );
        } else {
            $this->reportarPendiente(
                'Duplicados en personal_administrativo.user_id (columna user_id)',
                '2026_12_08_000001_update_personal_administrativo_add_rol_estado_contacto'
            );
        }

        $tieneAsignaciones = $schema->hasTable('asignaciones_supervision');
        if ($tieneAsignaciones) {
            $dupAsigActivas = DB::select("SELECT pasante_id, COUNT(*) AS total FROM asignaciones_supervision WHERE estado = 'activa' GROUP BY pasante_id HAVING COUNT(*) > 1");
            $bloqueantes += $this->reportarConteo(
                "Pasantes con más de 1 asignación 'activa' (bloquea uq_asignaciones_pasante_activa)",
                count($dupAsigActivas),
                true
            );
        } else {
            $this->reportarPendiente(
                "Pasantes con más de 1 asignación 'activa' (tabla asignaciones_supervision)",
                '2026_12_09_000001_create_asignaciones_supervision_table'
            );
        }

        // 1b. Consistencia entre pasantes.supervisor_id y asignaciones_supervision (estado = 'activa')
        if ($tieneAsignaciones && $schema->hasTable('pasantes') && $schema->hasColumn('pasantes', 'supervisor_id')) {
            $sinAsignacionActiva = (int) (DB::selectOne("
                SELECT COUNT(*) AS total
                FROM pasantes p
                WHERE p.supervisor_id IS NOT NULL
                  AND NOT EXISTS (
                      SELECT 1 FROM asignaciones_supervision a
                      WHERE a.pasante_id = p.id
                        AND a.estado = 'activa'
                  )
            ")->total ?? 0);
            $this->reportarConteo(
                "Pasantes con supervisor_id pero sin asignación 'activa' (ejecuta php artisan asignaciones:sincronizar)",
                $sinAsignacionActiva,
                false
            );

            $desincronizadas = (int) (DB::selectOne("
                SELECT COUNT(*) AS total
                FROM asignaciones_supervision a
                INNER JOIN pasantes p ON p.id = a.pasante_id
                WHERE a.estado = 'activa'
                  AND COALESCE(p.supervisor_id, 0) <> a.supervisor_id
            ")->total ?? 0);
            $this->reportarConteo(
                "Asignaciones 'activa' cuyo supervisor_id no coincide con pasantes.supervisor_id",
                $desincronizadas,
                false
            );
        } else {
            $this->reportarPendiente(
                'Consistencia entre pasantes.supervisor_id y asignaciones_supervision',
                '2026_12_09_000001_create_asignaciones_supervision_table'
            );
        }

        if ($schema->hasTable('pasantes') && $schema->hasColumn('pasantes', 'estudiante_id')) {
            $pasantesSinEstudiante = (int) (DB::selectOne('SELECT COUNT(*) AS total FROM pasantes WHERE estudiante_id IS NULL')->total ?? 0);
            $this->reportarConteo(
                'Pasantes con estudiante_id NULL (ejecuta php artisan pasantes:vincular-estudiantes)',
                $pasantesSinEstudiante,
                false
            );
        } else {
            $this->reportarPendiente('Pasantes con estudiante_id NULL', '2026_01_01_000004_create_pasantes_table');
        }

        // 1c. Existencia de tablas heredadas (postulaciones / usuarios)
        $tablasHeredadas = [];
        foreach (['postulaciones', 'usuarios'] as $tablaLegacy) {
            if ($schema->hasTable($tablaLegacy)) {
                $tablasHeredadas[] = $tablaLegacy;
            }
        }
        $this->reportarConteo(
            'Tablas heredadas presentes en la base de datos ('.(empty($tablasHeredadas) ? 'ninguna' : implode(', ', $tablasHeredadas)).')',
            count($tablasHeredadas),
            false
        );

        // 2. Índices inválidos en PostgreSQL
        if (DB::getDriverName() === 'pgsql') {
            $invalidos = DB::select('
                SELECT c.relname AS indexname
                FROM pg_class c
                JOIN pg_index i ON i.indexrelid = c.oid
                JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = current_schema()
                  AND i.indisvalid = false
            ');
            $bloqueantes += $this->reportarConteo(
                'Índices inválidos en PostgreSQL (pg_index.indisvalid = false)',
                count($invalidos),
                true
            );

            $pgTrgm = DB::selectOne("SELECT installed_version, default_version FROM pg_available_extensions WHERE name = 'pg_trgm'");
            if ($pgTrgm === null) {
                $this->line('[AVISO] Extensión pg_trgm no disponible en este PostgreSQL (la búsqueda operará sin índices GIN trigrama).');
            } elseif ($pgTrgm->installed_version !== null) {
                $this->line("[OK] Extensión pg_trgm instalada (v{$pgTrgm->installed_version}).");
            } elseif ($this->puedeCrearExtensionPgTrgm()) {
                $this->line("[OK] Extensión pg_trgm disponible (v{$pgTrgm->default_version}) y creable por este usuario.");
            } else {
                $this->line("[AVISO] Extensión pg_trgm disponible (v{$pgTrgm->default_version}), pero sin permisos de creación; la migración continuará sin índices trigrama.");
            }
        } else {
            $this->line('- Índices inválidos (pg_index.indisvalid = false): N/A fuera de PostgreSQL');
        }

        // 3. Usuarios con roles distintos de estudiante / supervisor / vice_decano
        if ($schema->hasTable('users') && $schema->hasColumn('users', 'rol')) {
            $rolesNoPermitidos = DB::table('users')
                ->whereRaw("LOWER(TRIM(COALESCE(rol, ''))) NOT IN ('estudiante', 'pasante', 'supervisor', 'vice_decano')")
                ->count();
            $this->reportarConteo(
                'Usuarios con rol distinto de estudiante, supervisor y vice_decano (quedarán sin acceso)',
                $rolesNoPermitidos,
                false
            );
        } else {
            $this->reportarPendiente('Usuarios con rol no permitido', '2026_01_01_000001_create_users_table');
        }

        // 4. Supervisores y vicedecanos sin registro activo en personal_administrativo
        if (
            $schema->hasTable('users')
            && $schema->hasTable('personal_administrativo')
            && $schema->hasColumn('personal_administrativo', 'user_id')
            && $schema->hasColumn('personal_administrativo', 'estado')
        ) {
            $adminSinPadronActivo = (int) (DB::selectOne("
                SELECT COUNT(*) AS total
                FROM users u
                WHERE LOWER(TRIM(COALESCE(u.rol, ''))) IN ('supervisor', 'vice_decano')
                  AND NOT EXISTS (
                      SELECT 1 FROM personal_administrativo pa
                      WHERE LOWER(TRIM(COALESCE(pa.estado, ''))) = 'activo'
                        AND (
                            pa.user_id = u.id
                            OR LOWER(TRIM(COALESCE(pa.correo_institucional, ''))) = LOWER(TRIM(COALESCE(u.correo_institucional, '')))
                        )
                  )
            ")->total ?? 0);
            $this->reportarConteo(
                'Supervisores/vicedecanos sin registro activo en personal_administrativo (perderán acceso)',
                $adminSinPadronActivo,
                false
            );
        } else {
            $this->reportarPendiente(
                'Supervisores/vicedecanos sin registro activo en personal_administrativo (columnas user_id y estado)',
                '2026_12_08_000001_update_personal_administrativo_add_rol_estado_contacto'
            );
        }

        // 5. Pasantes inactivos en el padrón con pasantía en curso
        if ($schema->hasTable('pasantes') && $schema->hasTable('estudiantes')) {
            $egresadosEnProceso = (int) (DB::selectOne("
                SELECT COUNT(*) AS total
                FROM pasantes p
                INNER JOIN estudiantes e ON e.id = p.estudiante_id
                WHERE e.es_estudiante_activo = ?
                  AND LOWER(TRIM(COALESCE(p.estado, ''))) = 'en_proceso'
            ", [false])->total ?? 0);
            $this->reportarConteo(
                "Estudiantes inactivos en padrón (es_estudiante_activo=false) con pasantía 'en_proceso'",
                $egresadosEnProceso,
                false
            );
        }

        // 6. Correos con mayúsculas o espacios
        $correosSuciosUsers = ($schema->hasTable('users') && $schema->hasColumn('users', 'correo_institucional'))
            ? DB::table('users')->whereRaw('correo_institucional IS NOT NULL AND correo_institucional <> LOWER(TRIM(correo_institucional))')->count()
            : 0;
        $correosSuciosEstP = ($schema->hasTable('estudiantes') && $schema->hasColumn('estudiantes', 'correo_principal'))
            ? DB::table('estudiantes')->whereRaw('correo_principal IS NOT NULL AND correo_principal <> LOWER(TRIM(correo_principal))')->count()
            : 0;
        $correosSuciosEstS = ($schema->hasTable('estudiantes') && $schema->hasColumn('estudiantes', 'correo_secundario'))
            ? DB::table('estudiantes')->whereRaw('correo_secundario IS NOT NULL AND correo_secundario <> LOWER(TRIM(correo_secundario))')->count()
            : 0;
        $correosSuciosPersonal = ($schema->hasTable('personal_administrativo') && $schema->hasColumn('personal_administrativo', 'correo_institucional'))
            ? DB::table('personal_administrativo')->whereRaw('correo_institucional IS NOT NULL AND correo_institucional <> LOWER(TRIM(correo_institucional))')->count()
            : 0;

        $this->reportarConteo(
            'Correos con mayúsculas o espacios (users / est.principal / est.secundario / personal)',
            $correosSuciosUsers + $correosSuciosEstP + $correosSuciosEstS + $correosSuciosPersonal,
            false
        );

        // 7. Comprobaciones para migraciones del módulo de Estudiantes asignados y expediente
        if ($schema->hasTable('estudiantes') && $schema->hasColumn('estudiantes', 'condicion')) {
            $condicionesInvalidas = DB::table('estudiantes')
                ->whereNotNull('condicion')
                ->whereNotIn('condicion', ['estudiante', 'egresado'])
                ->count();
            $bloqueantes += $this->reportarConteo(
                'Valores inválidos en estudiantes.condicion (bloquea chk_estudiantes_condicion)',
                $condicionesInvalidas,
                true
            );
        } else {
            $this->reportarPendiente(
                'Valores inválidos en estudiantes.condicion (columna condicion)',
                '2026_12_10_000001_create_estudiantes_asignados_schema'
            );
        }

        if ($schema->hasTable('empresas')) {
            $dupEmpresas = DB::select('SELECT nombre_normalizado, COUNT(*) AS total FROM empresas GROUP BY nombre_normalizado HAVING COUNT(*) > 1');
            $bloqueantes += $this->reportarConteo(
                'Duplicados en empresas.nombre_normalizado',
                count($dupEmpresas),
                true
            );
        } else {
            $this->reportarPendiente(
                'Duplicados en empresas.nombre_normalizado (tabla empresas)',
                '2026_12_10_000001_create_estudiantes_asignados_schema'
            );
        }

        if ($schema->hasTable('informes_finales')) {
            $institucionesLargas = (int) (DB::selectOne('SELECT COUNT(*) AS total FROM informes_finales WHERE LENGTH(TRIM(COALESCE(institucion, \'\'))) > 150')->total ?? 0);
            $bloqueantes += $this->reportarConteo(
                'Informes finales con institución > 150 caracteres (excede empresas.nombre)',
                $institucionesLargas,
                true
            );
        }

        $huerfanosCv = $schema->hasTable('curriculum_vitae')
            ? (int) (DB::selectOne('SELECT COUNT(*) AS total FROM curriculum_vitae c WHERE c.usuario_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM users u WHERE u.id = c.usuario_id)')->total ?? 0)
            : 0;
        $huerfanosPortafolio = $schema->hasTable('portafolios')
            ? (int) (DB::selectOne('SELECT COUNT(*) AS total FROM portafolios po WHERE NOT EXISTS (SELECT 1 FROM users u WHERE u.id = po.usuario_id)')->total ?? 0)
            : 0;
        $bloqueantes += $this->reportarConteo(
            'Registros huérfanos en curriculum_vitae o portafolios sin usuario válido',
            $huerfanosCv + $huerfanosPortafolio,
            true
        );

        // 8. Extensión GD con soporte JPEG y WebP (solo informativo sobre el PHP local)
        $faltantesGd = self::formatosGdFaltantes();
        if ($faltantesGd !== []) {
            $this->line('[AVISO] GD de este PHP (local) sin soporte: '.implode(', ', $faltantesGd));
        } else {
            $this->line('[OK] GD de este PHP (local) con JPEG y WebP');
        }

        if ($bloqueantes > 0) {
            $this->error("RESULTADO: {$bloqueantes} bloqueante(s) detectado(s). NO ejecutes el despliegue ni las migraciones hasta corregirlos.");

            return self::FAILURE;
        }

        $this->info('RESULTADO: 0 bloqueantes. Apto para ejecutar migraciones y desplegar.');

        return self::SUCCESS;
    }

    private function reportarPendiente(string $descripcion, string $migracion): void
    {
        $this->line("[PENDIENTE] se crea en la migración {$migracion} ({$descripcion}).");
    }

    private function reportarConteo(string $descripcion, int $total, bool $esBloqueante): int
    {
        if ($total > 0 && $esBloqueante) {
            $this->error("[BLOQUEANTE] {$descripcion}: {$total}");

            return 1;
        }

        $etiqueta = $total > 0 ? '[AVISO]' : '[OK]';
        $this->line("{$etiqueta} {$descripcion}: {$total}");

        return 0;
    }

    private function puedeCrearExtensionPgTrgm(): bool
    {
        $permiso = DB::selectOne("
            SELECT
                u.usesuper AS es_super,
                EXISTS (
                    SELECT 1
                    FROM pg_database d
                    WHERE d.datname = current_database()
                      AND (
                          d.datdba = (SELECT oid FROM pg_roles WHERE rolname = current_user)
                          OR has_database_privilege(current_user, d.datname, 'CREATE')
                      )
                ) AS puede_db
            FROM pg_user u
            WHERE u.usename = current_user
        ");

        return $permiso !== null && (bool) ($permiso->es_super || $permiso->puede_db);
    }

    /**
     * @param  array<string, mixed>|null  $gdInfo
     * @return list<string>
     */
    public static function formatosGdFaltantes(?array $gdInfo = null): array
    {
        $info = $gdInfo ?? (function_exists('gd_info') ? gd_info() : []);
        $faltantes = [];

        if (empty($info['JPEG Support'])) {
            $faltantes[] = 'JPEG Support';
        }
        if (empty($info['WebP Support'])) {
            $faltantes[] = 'WebP Support';
        }

        return $faltantes;
    }
}
