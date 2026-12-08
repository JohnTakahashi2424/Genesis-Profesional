<?php

use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Migración preservada por compatibilidad de historial.
     * Los datos de estudiantes fueron retirados; los datos ficticios de prueba
     * residen únicamente en los seeders locales.
     */
    public function up(): void
    {
        // Sin operaciones de inserción ni modificación de personas reales.
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Sin eliminación de registros existentes.
    }
};
