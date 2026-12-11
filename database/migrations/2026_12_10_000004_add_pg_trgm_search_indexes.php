<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Requerido por PostgreSQL para CREATE INDEX CONCURRENTLY fuera de transacción.
     */
    public $withinTransaction = false;

    public function up(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        if (! $this->asegurarExtensionPgTrgm()) {
            return;
        }

        $this->aplicarIndicesPostgres();
    }

    public function down(): void
    {
        if (DB::getDriverName() !== 'pgsql') {
            return;
        }

        foreach (array_reverse($this->definicionesIndices()) as [$nombre, $sql]) {
            DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$nombre}");
        }
    }

    private function asegurarExtensionPgTrgm(): bool
    {
        $instalada = DB::selectOne("SELECT 1 FROM pg_extension WHERE extname = 'pg_trgm' LIMIT 1");
        if ($instalada !== null) {
            return true;
        }

        try {
            DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

            return true;
        } catch (Throwable $e) {
            Log::warning('No se pudo habilitar pg_trgm; la búsqueda seguirá operando sin índices GIN trigrama: '.$e->getMessage());

            return false;
        }
    }

    private function aplicarIndicesPostgres(): void
    {
        $timeoutAnterior = (string) config('database.connections.pgsql.server_options.statement_timeout', '10000');
        DB::statement('SET statement_timeout = 0');
        DB::statement("SET lock_timeout = '2s'");

        try {
            foreach ($this->definicionesIndices() as [$nombre, $sql]) {
                if ($this->esIndiceInvalidoPg($nombre)) {
                    DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$nombre}");
                }

                DB::statement($sql);

                if ($this->esIndiceInvalidoPg($nombre)) {
                    DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$nombre}");
                    DB::statement($sql);

                    if ($this->esIndiceInvalidoPg($nombre)) {
                        DB::statement("DROP INDEX CONCURRENTLY IF EXISTS {$nombre}");
                        throw new RuntimeException("El índice GIN {$nombre} quedó inválido (indisvalid = false) en PostgreSQL.");
                    }
                }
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
     * Índices GIN trigrama sobre las expresiones exactas de búsqueda en
     * SupervisionController::estudiantes y SupervisionController::pasantesParaAsignacion.
     *
     * @return list<array{0: string, 1: string}>
     */
    private function definicionesIndices(): array
    {
        return [
            [
                'idx_trgm_users_nombres',
                "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trgm_users_nombres ON users USING gin ((LOWER(COALESCE(nombres, ''))) gin_trgm_ops)",
            ],
            [
                'idx_trgm_users_apellidos',
                "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trgm_users_apellidos ON users USING gin ((LOWER(COALESCE(apellidos, ''))) gin_trgm_ops)",
            ],
            [
                'idx_trgm_users_nombre_completo',
                "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trgm_users_nombre_completo ON users USING gin ((LOWER(TRIM(COALESCE(nombres, '') || ' ' || COALESCE(apellidos, '')))) gin_trgm_ops)",
            ],
            [
                'idx_trgm_users_correo',
                "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trgm_users_correo ON users USING gin ((LOWER(COALESCE(correo_institucional, ''))) gin_trgm_ops)",
            ],
            [
                'idx_trgm_estudiantes_codigo',
                "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trgm_estudiantes_codigo ON estudiantes USING gin ((LOWER(COALESCE(codigo_estudiante, ''))) gin_trgm_ops)",
            ],
            [
                'idx_trgm_estudiantes_carrera',
                "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trgm_estudiantes_carrera ON estudiantes USING gin ((LOWER(COALESCE(carrera, ''))) gin_trgm_ops)",
            ],
            [
                'idx_trgm_empresas_nombre',
                "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trgm_empresas_nombre ON empresas USING gin ((LOWER(COALESCE(nombre, ''))) gin_trgm_ops)",
            ],
            [
                'idx_trgm_areas_pasantia_nombre',
                "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trgm_areas_pasantia_nombre ON areas_pasantia USING gin ((LOWER(COALESCE(nombre, ''))) gin_trgm_ops)",
            ],
            [
                'idx_trgm_pasantes_area_otro',
                "CREATE INDEX CONCURRENTLY IF NOT EXISTS idx_trgm_pasantes_area_otro ON pasantes USING gin ((LOWER(COALESCE(area_otro, ''))) gin_trgm_ops)",
            ],
        ];
    }
};
