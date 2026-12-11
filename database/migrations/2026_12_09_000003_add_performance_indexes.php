<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Requerido por PostgreSQL para ejecutar CREATE INDEX CONCURRENTLY fuera de transacción.
     */
    public $withinTransaction = false;

    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
            $this->aplicarIndicesPostgres();

            return;
        }

        // SQLite no soporta CONCURRENTLY; soporta índices funcionales (>=3.9) y parciales (>=3.8).
        foreach ($this->definicionesIndices(false) as [$nombre, $sql]) {
            DB::statement($sql);
        }
    }

    public function down(): void
    {
        $concurrently = DB::getDriverName() === 'pgsql' ? 'CONCURRENTLY ' : '';

        foreach (array_reverse($this->definicionesIndices(false)) as [$nombre, $sql]) {
            DB::statement("DROP INDEX {$concurrently}IF EXISTS {$nombre}");
        }
    }

    private function aplicarIndicesPostgres(): void
    {
        $timeoutAnterior = (string) config('database.connections.pgsql.server_options.statement_timeout', '10000');
        DB::statement('SET statement_timeout = 0');
        DB::statement("SET lock_timeout = '2s'");

        try {
            foreach ($this->definicionesIndices(true) as [$nombre, $sql]) {
                if ($this->esIndiceInvalidoPg($nombre)) {
                    DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$nombre}");
                }

                DB::statement($sql);

                if ($this->esIndiceInvalidoPg($nombre)) {
                    DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$nombre}");
                    DB::statement($sql);

                    if ($this->esIndiceInvalidoPg($nombre)) {
                        DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$nombre}");
                        throw new \RuntimeException("El índice {$nombre} quedó inválido (indisvalid = false) en PostgreSQL.");
                    }
                }
            }

            $invalidos = DB::select("
                SELECT c.relname AS indexname
                FROM pg_class c
                JOIN pg_index i ON i.indexrelid = c.oid
                JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = current_schema()
                  AND i.indisvalid = false
            ");
            if (!empty($invalidos)) {
                $nombres = implode(', ', array_map(static fn ($r): string => (string) $r->indexname, $invalidos));
                throw new \RuntimeException("Se detectaron índices inválidos tras la migración: {$nombres}");
            }
        } finally {
            DB::statement("SET statement_timeout = '" . (ctype_digit($timeoutAnterior) ? $timeoutAnterior : '10000') . "'");
            DB::statement('SET lock_timeout = 0');
        }
    }

    private function esIndiceInvalidoPg(string $nombre): bool
    {
        $fila = DB::selectOne("
            SELECT i.indisvalid
            FROM pg_class c
            JOIN pg_index i ON i.indexrelid = c.oid
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = current_schema()
              AND c.relname = ?
            LIMIT 1
        ", [$nombre]);

        return $fila !== null && !$fila->indisvalid;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function definicionesIndices(bool $pgsql): array
    {
        $concurrently = $pgsql ? 'CONCURRENTLY ' : '';
        $exprWrap = $pgsql
            ? static fn (string $expr): string => "({$expr})"
            : static fn (string $expr): string => $expr;

        return [
            [
                'idx_users_correo_lower_trim',
                "CREATE INDEX {$concurrently}IF NOT EXISTS idx_users_correo_lower_trim ON users (" . $exprWrap('LOWER(TRIM(correo_institucional))') . ')',
            ],
            [
                'idx_estudiantes_correo_principal_lower_trim',
                "CREATE INDEX {$concurrently}IF NOT EXISTS idx_estudiantes_correo_principal_lower_trim ON estudiantes (" . $exprWrap('LOWER(TRIM(correo_principal))') . ')',
            ],
            [
                'idx_estudiantes_correo_secundario_lower_trim',
                "CREATE INDEX {$concurrently}IF NOT EXISTS idx_estudiantes_correo_secundario_lower_trim ON estudiantes (" . $exprWrap('LOWER(TRIM(correo_secundario))') . ')',
            ],
            [
                'idx_estudiantes_codigo_lower_trim',
                "CREATE INDEX {$concurrently}IF NOT EXISTS idx_estudiantes_codigo_lower_trim ON estudiantes (" . $exprWrap('LOWER(TRIM(codigo_estudiante))') . ')',
            ],
            [
                'idx_personal_admin_correo_lower_trim',
                "CREATE INDEX {$concurrently}IF NOT EXISTS idx_personal_admin_correo_lower_trim ON personal_administrativo (" . $exprWrap('LOWER(TRIM(correo_institucional))') . ')',
            ],
            [
                'personal_administrativo_user_id_unique',
                "CREATE UNIQUE INDEX {$concurrently}IF NOT EXISTS personal_administrativo_user_id_unique ON personal_administrativo (user_id)",
            ],
            [
                'idx_pasantes_supervisor_estado',
                "CREATE INDEX {$concurrently}IF NOT EXISTS idx_pasantes_supervisor_estado ON pasantes (supervisor_id, estado)",
            ],
            [
                'pasantes_user_id_unique',
                "CREATE UNIQUE INDEX {$concurrently}IF NOT EXISTS pasantes_user_id_unique ON pasantes (user_id)",
            ],
            [
                'uq_asignaciones_pasante_activa',
                "CREATE UNIQUE INDEX {$concurrently}IF NOT EXISTS uq_asignaciones_pasante_activa ON asignaciones_supervision (pasante_id) WHERE estado = 'activa'",
            ],
            [
                'idx_reportes_pasante_estado',
                "CREATE INDEX {$concurrently}IF NOT EXISTS idx_reportes_pasante_estado ON reportes (pasante_id, estado)",
            ],
            [
                'idx_informes_finales_pasante_estado',
                "CREATE INDEX {$concurrently}IF NOT EXISTS idx_informes_finales_pasante_estado ON informes_finales (pasante_id, estado)",
            ],
        ];
    }
};
