<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega el nombre del encargado en la empresa (persona de la empresa que tiene
     * al pasante a su cargo). Lo registra el Vicedecano al asignar, igual que la empresa.
     * Las filas existentes quedan en NULL: nunca se rellenan con el supervisor.
     */
    public function up(): void
    {
        if (Schema::hasTable('pasantes') && ! Schema::hasColumn('pasantes', 'encargado_nombre')) {
            Schema::table('pasantes', function (Blueprint $table) {
                $table->string('encargado_nombre', 150)
                    ->nullable()
                    ->after('empresa_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('pasantes') && Schema::hasColumn('pasantes', 'encargado_nombre')) {
            Schema::table('pasantes', function (Blueprint $table) {
                $table->dropColumn('encargado_nombre');
            });
        }
    }
};
