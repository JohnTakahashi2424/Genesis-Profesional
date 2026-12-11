<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea catálogo areas_pasantia, empresas, accesos_expediente y columnas
     * empresa_id / area_id / area_otro / fecha_inicio_pasantia en pasantes
     * y condicion en estudiantes.
     */
    public function up(): void
    {
        if (! Schema::hasTable('areas_pasantia')) {
            Schema::create('areas_pasantia', function (Blueprint $table) {
                $table->id();
                $table->string('codigo', 50)->unique();
                $table->string('nombre', 100);
                $table->unsignedSmallInteger('orden')->default(0);
                $table->boolean('activo')->default(true);
                $table->timestamps();
            });
        }

        $ahora = now();
        $areas = [
            ['codigo' => 'frontend', 'nombre' => 'Frontend', 'orden' => 1],
            ['codigo' => 'backend', 'nombre' => 'Backend', 'orden' => 2],
            ['codigo' => 'full_stack', 'nombre' => 'Full Stack', 'orden' => 3],
            ['codigo' => 'ux_ui', 'nombre' => 'UX/UI', 'orden' => 4],
            ['codigo' => 'qa', 'nombre' => 'QA', 'orden' => 5],
            ['codigo' => 'redes', 'nombre' => 'Redes', 'orden' => 6],
            ['codigo' => 'ciberseguridad', 'nombre' => 'Ciberseguridad', 'orden' => 7],
            ['codigo' => 'infraestructura', 'nombre' => 'Infraestructura', 'orden' => 8],
        ];

        foreach ($areas as $area) {
            DB::table('areas_pasantia')->updateOrInsert(
                ['codigo' => $area['codigo']],
                [
                    'nombre' => $area['nombre'],
                    'orden' => $area['orden'],
                    'activo' => true,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]
            );
        }

        if (! Schema::hasTable('empresas')) {
            Schema::create('empresas', function (Blueprint $table) {
                $table->id();
                $table->string('nombre', 150);
                $table->string('nombre_normalizado', 150)->unique();
                $table->timestamps();
            });
        }

        if (Schema::hasTable('pasantes')) {
            Schema::table('pasantes', function (Blueprint $table) {
                if (! Schema::hasColumn('pasantes', 'empresa_id')) {
                    $table->foreignId('empresa_id')
                        ->nullable()
                        ->after('supervisor_id')
                        ->constrained('empresas')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn('pasantes', 'area_id')) {
                    $table->foreignId('area_id')
                        ->nullable()
                        ->after('empresa_id')
                        ->constrained('areas_pasantia')
                        ->nullOnDelete();
                }
                if (! Schema::hasColumn('pasantes', 'area_otro')) {
                    $table->string('area_otro', 100)
                        ->nullable()
                        ->after('area_id');
                }
                if (! Schema::hasColumn('pasantes', 'fecha_inicio_pasantia')) {
                    $table->date('fecha_inicio_pasantia')
                        ->nullable()
                        ->after('area_otro');
                }
            });

            if (DB::getDriverName() === 'pgsql' && Schema::hasColumn('pasantes', 'area_id') && Schema::hasColumn('pasantes', 'area_otro')) {
                $existeCheckArea = DB::selectOne("
                    SELECT 1
                    FROM pg_constraint
                    WHERE conname = 'chk_pasantes_area_excluyente'
                      AND conrelid = 'pasantes'::regclass
                    LIMIT 1
                ");

                if ($existeCheckArea === null) {
                    DB::statement("ALTER TABLE pasantes ADD CONSTRAINT chk_pasantes_area_excluyente CHECK (NOT (area_id IS NOT NULL AND area_otro IS NOT NULL AND TRIM(area_otro) <> ''))");
                }
            }
        }

        if (Schema::hasTable('estudiantes') && ! Schema::hasColumn('estudiantes', 'condicion')) {
            Schema::table('estudiantes', function (Blueprint $table) {
                $table->string('condicion', 20)
                    ->nullable()
                    ->after('es_estudiante_activo');
            });
        }

        if (DB::getDriverName() === 'pgsql' && Schema::hasTable('estudiantes') && Schema::hasColumn('estudiantes', 'condicion')) {
            $existeCheck = DB::selectOne("
                SELECT 1
                FROM pg_constraint
                WHERE conname = 'chk_estudiantes_condicion'
                  AND conrelid = 'estudiantes'::regclass
                LIMIT 1
            ");

            if ($existeCheck === null) {
                DB::statement("ALTER TABLE estudiantes ADD CONSTRAINT chk_estudiantes_condicion CHECK (condicion IS NULL OR condicion IN ('estudiante', 'egresado'))");
            }
        }

        if (! Schema::hasTable('accesos_expediente')) {
            Schema::create('accesos_expediente', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')
                    ->constrained('users')
                    ->cascadeOnDelete();
                $table->foreignId('pasante_id')
                    ->constrained('pasantes')
                    ->cascadeOnDelete();
                $table->string('ip', 45)->nullable();
                $table->string('user_agent', 255)->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['pasante_id', 'created_at'], 'idx_accesos_exp_pasante_fecha');
                $table->index(['user_id', 'created_at'], 'idx_accesos_exp_user_fecha');
            });
        }
    }

    /**
     * Revierte únicamente las tablas, columnas y restricciones creadas en esta migración.
     */
    public function down(): void
    {
        Schema::dropIfExists('accesos_expediente');

        if (DB::getDriverName() === 'pgsql' && Schema::hasTable('estudiantes')) {
            DB::statement('ALTER TABLE estudiantes DROP CONSTRAINT IF EXISTS chk_estudiantes_condicion');
        }

        if (Schema::hasTable('estudiantes') && Schema::hasColumn('estudiantes', 'condicion')) {
            Schema::table('estudiantes', function (Blueprint $table) {
                $table->dropColumn('condicion');
            });
        }

        if (DB::getDriverName() === 'pgsql' && Schema::hasTable('pasantes')) {
            DB::statement('ALTER TABLE pasantes DROP CONSTRAINT IF EXISTS chk_pasantes_area_excluyente');
        }

        if (Schema::hasTable('pasantes')) {
            Schema::table('pasantes', function (Blueprint $table) {
                if (Schema::hasColumn('pasantes', 'fecha_inicio_pasantia')) {
                    $table->dropColumn('fecha_inicio_pasantia');
                }
                if (Schema::hasColumn('pasantes', 'area_otro')) {
                    $table->dropColumn('area_otro');
                }
                if (Schema::hasColumn('pasantes', 'area_id')) {
                    $table->dropForeign(['area_id']);
                    $table->dropColumn('area_id');
                }
                if (Schema::hasColumn('pasantes', 'empresa_id')) {
                    $table->dropForeign(['empresa_id']);
                    $table->dropColumn('empresa_id');
                }
            });
        }

        Schema::dropIfExists('empresas');
        Schema::dropIfExists('areas_pasantia');
    }
};
