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
        if (DB::getDriverName() === 'pgsql') {
            $this->aplicarIndicesPostgres();

            return;
        }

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
                        throw new RuntimeException("El índice {$nombre} quedó inválido (indisvalid = false) en PostgreSQL.");
                    }
                }
            }

            $invalidos = DB::select('
                SELECT c.relname AS indexname
                FROM pg_class c
                JOIN pg_index i ON i.indexrelid = c.oid
                JOIN pg_namespace n ON n.oid = c.relnamespace
                WHERE n.nspname = current_schema()
                  AND i.indisvalid = false
            ');

            if (! empty($invalidos)) {
                $nombres = implode(', ', array_map(static fn ($r): string => (string) $r->indexname, $invalidos));
                throw new RuntimeException("Se detectaron índices inválidos tras la migración: {$nombres}");
            }
        } finally {
            DB::statement("SET statement_timeout = '".(ctype_digit($timeoutAnterior) ? $timeoutAnterior : '10000')."'");
            DB::statement('SET lock_timeout = 0');
        }
    }

    private function esIndiceInvalidoPg(string $nombre): bool
    {
        $fila = DB::selectOne('
            SELECT i.indisvalid
            FROM pg_class c
            JOIN pg_index i ON i.indexrelid = c.oid
            JOIN pg_namespace n ON n.oid = c.relnamespace
            WHERE n.nspname = current_schema()
              AND c.relname = ?
            LIMIT 1
        ', [$nombre]);

        return $fila !== null && ! $fila->indisvalid;
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function definicionesIndices(bool $pgsql): array
    {
        $concurrently = $pgsql ? 'CONCURRENTLY ' : '';

        return [
            ['idx_reportes_updated_at', "CREATE INDEX {$concurrently}IF NOT EXISTS idx_reportes_updated_at ON reportes (updated_at)"],
            ['idx_informes_finales_updated_at', "CREATE INDEX {$concurrently}IF NOT EXISTS idx_informes_finales_updated_at ON informes_finales (updated_at)"],
            ['idx_pasantes_updated_at', "CREATE INDEX {$concurrently}IF NOT EXISTS idx_pasantes_updated_at ON pasantes (updated_at)"],
            ['idx_asig_supervision_updated_at', "CREATE INDEX {$concurrently}IF NOT EXISTS idx_asig_supervision_updated_at ON asignaciones_supervision (updated_at)"],
            ['idx_cv_updated_at', "CREATE INDEX {$concurrently}IF NOT EXISTS idx_cv_updated_at ON curriculum_vitae (updated_at)"],
            ['idx_fotos_perfil_updated_at', "CREATE INDEX {$concurrently}IF NOT EXISTS idx_fotos_perfil_updated_at ON fotos_perfil (updated_at)"],
            ['idx_empresas_updated_at', "CREATE INDEX {$concurrently}IF NOT EXISTS idx_empresas_updated_at ON empresas (updated_at)"],
            ['idx_personal_admin_updated_at', "CREATE INDEX {$concurrently}IF NOT EXISTS idx_personal_admin_updated_at ON personal_administrativo (updated_at)"],
        ];
    }
};
