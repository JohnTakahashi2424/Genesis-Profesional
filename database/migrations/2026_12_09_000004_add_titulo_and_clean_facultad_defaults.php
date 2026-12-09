<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega el prefijo académico `titulo` a personal_administrativo y elimina
     * el valor por defecto fijo de `facultad` en personal_administrativo y asignaciones_supervision.
     */
    public function up(): void
    {
        $esSqlite = DB::getDriverName() === 'sqlite';

        if (Schema::hasTable('personal_administrativo')) {
            if (!Schema::hasColumn('personal_administrativo', 'titulo')) {
                Schema::table('personal_administrativo', function (Blueprint $table) {
                    $table->string('titulo', 20)->nullable()->after('apellidos');
                });
            }

            if (Schema::hasColumn('personal_administrativo', 'facultad')) {
                if ($esSqlite) {
                    // SQLite reconstruye la tabla en ->change() y no sabe regenerar índices funcionales.
                    DB::statement('DROP INDEX IF EXISTS idx_personal_admin_correo_lower_trim');
                }

                Schema::table('personal_administrativo', function (Blueprint $table) {
                    $table->string('facultad', 150)->nullable()->default(null)->change();
                });

                if ($esSqlite) {
                    DB::statement('CREATE INDEX IF NOT EXISTS idx_personal_admin_correo_lower_trim ON personal_administrativo (LOWER(TRIM(correo_institucional)))');
                }
            }
        }

        if (Schema::hasTable('asignaciones_supervision') && Schema::hasColumn('asignaciones_supervision', 'facultad')) {
            if ($esSqlite) {
                DB::statement('DROP INDEX IF EXISTS uq_asignaciones_pasante_activa');
            }

            Schema::table('asignaciones_supervision', function (Blueprint $table) {
                $table->string('facultad', 150)->nullable()->default(null)->change();
            });

            if ($esSqlite) {
                DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS uq_asignaciones_pasante_activa ON asignaciones_supervision (pasante_id) WHERE estado = 'activa'");
            }
        }
    }

    /**
     * Revierte únicamente los cambios aplicados en up().
     */
    public function down(): void
    {
        $esSqlite = DB::getDriverName() === 'sqlite';

        if (Schema::hasTable('asignaciones_supervision') && Schema::hasColumn('asignaciones_supervision', 'facultad')) {
            DB::table('asignaciones_supervision')
                ->whereNull('facultad')
                ->update(['facultad' => 'Facultad de Ciencias y Tecnología']);

            if ($esSqlite) {
                DB::statement('DROP INDEX IF EXISTS uq_asignaciones_pasante_activa');
            }

            Schema::table('asignaciones_supervision', function (Blueprint $table) {
                $table->string('facultad', 150)
                    ->default('Facultad de Ciencias y Tecnología')
                    ->nullable(false)
                    ->change();
            });

            if ($esSqlite) {
                DB::statement("CREATE UNIQUE INDEX IF NOT EXISTS uq_asignaciones_pasante_activa ON asignaciones_supervision (pasante_id) WHERE estado = 'activa'");
            }
        }

        if (Schema::hasTable('personal_administrativo')) {
            if (Schema::hasColumn('personal_administrativo', 'facultad')) {
                DB::table('personal_administrativo')
                    ->whereNull('facultad')
                    ->update(['facultad' => 'Facultad de Ciencias y Tecnología']);

                if ($esSqlite) {
                    DB::statement('DROP INDEX IF EXISTS idx_personal_admin_correo_lower_trim');
                }

                Schema::table('personal_administrativo', function (Blueprint $table) {
                    $table->string('facultad', 150)
                        ->default('Facultad de Ciencias y Tecnología')
                        ->nullable(false)
                        ->change();
                });

                if ($esSqlite) {
                    DB::statement('CREATE INDEX IF NOT EXISTS idx_personal_admin_correo_lower_trim ON personal_administrativo (LOWER(TRIM(correo_institucional)))');
                }
            }

            if (Schema::hasColumn('personal_administrativo', 'titulo')) {
                Schema::table('personal_administrativo', function (Blueprint $table) {
                    $table->dropColumn('titulo');
                });
            }
        }
    }
};
