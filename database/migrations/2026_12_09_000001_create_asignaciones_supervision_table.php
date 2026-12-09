<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla asignaciones_supervision para que Vicedecano asigne pasantes
     * a supervisores y añade facultad a personal_administrativo.
     */
    public function up(): void
    {
        if (Schema::hasTable('personal_administrativo') && !Schema::hasColumn('personal_administrativo', 'facultad')) {
            Schema::table('personal_administrativo', function (Blueprint $table) {
                $table->string('facultad', 150)
                    ->default('Facultad de Ciencias y Tecnología')
                    ->after('direccion');
            });
        }

        if (!Schema::hasTable('asignaciones_supervision')) {
            Schema::create('asignaciones_supervision', function (Blueprint $table) {
                $table->id();
                $table->foreignId('pasante_id')
                    ->constrained('pasantes')
                    ->cascadeOnDelete();
                $table->foreignId('supervisor_id')
                    ->constrained('users')
                    ->cascadeOnDelete();
                $table->foreignId('asignado_por_id')
                    ->nullable()
                    ->constrained('users')
                    ->nullOnDelete();
                $table->string('facultad', 150)->default('Facultad de Ciencias y Tecnología');
                $table->string('estado', 30)->default('activa');
                $table->text('observaciones')->nullable();
                $table->timestamp('fecha_asignacion')->useCurrent();
                $table->timestamps();

                $table->index(['supervisor_id', 'estado'], 'idx_asig_supervisor_estado');
                $table->index(['pasante_id', 'estado'], 'idx_asig_pasante_estado');
            });
        }
    }

    /**
     * Revierte la creación de asignaciones_supervision y la columna facultad.
     */
    public function down(): void
    {
        Schema::dropIfExists('asignaciones_supervision');

        if (Schema::hasTable('personal_administrativo') && Schema::hasColumn('personal_administrativo', 'facultad')) {
            Schema::table('personal_administrativo', function (Blueprint $table) {
                $table->dropColumn('facultad');
            });
        }
    }
};
