<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Requerido por PostgreSQL para CREATE INDEX CONCURRENTLY fuera de transacción.
     */
    public $withinTransaction = false;

    public function up(): void
    {
        $driver = DB::getDriverName();

        if ($driver === 'pgsql') {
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
            [
                'idx_reportes_pasante_created_at',
                "CREATE INDEX {$concurrently}IF NOT EXISTS idx_reportes_pasante_created_at ON reportes (pasante_id, created_at)",
            ],
            [
                'idx_cv_usuario_id',
                "CREATE INDEX {$concurrently}IF NOT EXISTS idx_cv_usuario_id ON curriculum_vitae (usuario_id)",
            ],
            [
                'idx_portafolios_usuario_id',
                "CREATE INDEX {$concurrently}IF NOT EXISTS idx_portafolios_usuario_id ON portafolios (usuario_id)",
            ],
        ];
    }
};
