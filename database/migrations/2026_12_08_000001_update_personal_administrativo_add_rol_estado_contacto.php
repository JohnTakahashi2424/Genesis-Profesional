<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega columnas de rol, estado y contacto a personal_administrativo
     * sin eliminar datos existentes.
     */
    public function up(): void
    {
        Schema::table('personal_administrativo', function (Blueprint $table) {
            if (!Schema::hasColumn('personal_administrativo', 'user_id')) {
                $table->foreignId('user_id')
                    ->nullable()
                    ->after('id')
                    ->constrained('users')
                    ->nullOnDelete();
            }
            if (!Schema::hasColumn('personal_administrativo', 'rol')) {
                $table->string('rol', 30)->default('supervisor')->after('cargo');
            }
            if (!Schema::hasColumn('personal_administrativo', 'estado')) {
                $table->string('estado', 20)->default('activo')->after('rol');
            }
            if (!Schema::hasColumn('personal_administrativo', 'telefono')) {
                $table->string('telefono', 20)->nullable()->after('estado');
            }
            if (!Schema::hasColumn('personal_administrativo', 'direccion')) {
                $table->text('direccion')->nullable()->after('telefono');
            }
            $table->string('password')->nullable()->change();
        });

        if (Schema::hasColumn('personal_administrativo', 'cargo')) {
            DB::table('personal_administrativo')
                ->whereNotNull('cargo')
                ->where('cargo', '!=', '')
                ->update(['rol' => DB::raw('cargo')]);
        }
    }

    /**
     * Revierte las columnas añadidas a personal_administrativo.
     */
    public function down(): void
    {
        Schema::table('personal_administrativo', function (Blueprint $table) {
            if (Schema::hasColumn('personal_administrativo', 'user_id')) {
                $table->dropConstrainedForeignId('user_id');
            }
            $cols = array_values(array_filter(
                ['rol', 'estado', 'telefono', 'direccion'],
                static fn (string $col): bool => Schema::hasColumn('personal_administrativo', $col)
            ));
            if (!empty($cols)) {
                $table->dropColumn($cols);
            }
        });
    }
};
