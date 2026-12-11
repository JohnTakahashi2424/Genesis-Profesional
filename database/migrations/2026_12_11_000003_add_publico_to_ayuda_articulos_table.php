<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TITULOS_PUBLICOS = [
        'Cómo iniciar sesión con tu correo institucional',
        'Cómo recuperar tu contraseña en 90 segundos',
    ];

    public function up(): void
    {
        if (Schema::hasTable('ayuda_articulos') && ! Schema::hasColumn('ayuda_articulos', 'publico')) {
            Schema::table('ayuda_articulos', function (Blueprint $table) {
                $table->boolean('publico')->default(false)->after('activo');
                $table->index(['publico', 'activo', 'orden'], 'idx_ayuda_articulos_publico_activo_orden');
            });
        }

        if (Schema::hasTable('ayuda_articulos') && Schema::hasColumn('ayuda_articulos', 'publico')) {
            DB::table('ayuda_articulos')->update(['publico' => false]);
            DB::table('ayuda_articulos')
                ->whereIn('titulo', self::TITULOS_PUBLICOS)
                ->update(['publico' => true]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('ayuda_articulos') && Schema::hasColumn('ayuda_articulos', 'publico')) {
            Schema::table('ayuda_articulos', function (Blueprint $table) {
                $table->dropIndex('idx_ayuda_articulos_publico_activo_orden');
                $table->dropColumn('publico');
            });
        }
    }
};
