<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega el prefijo académico `titulo` a personal_administrativo.
     */
    public function up(): void
    {
        if (Schema::hasTable('personal_administrativo') && !Schema::hasColumn('personal_administrativo', 'titulo')) {
            Schema::table('personal_administrativo', function (Blueprint $table) {
                $table->string('titulo', 20)->nullable()->after('apellidos');
            });
        }
    }

    /**
     * Revierte únicamente la columna titulo creada en up().
     */
    public function down(): void
    {
        if (Schema::hasTable('personal_administrativo') && Schema::hasColumn('personal_administrativo', 'titulo')) {
            Schema::table('personal_administrativo', function (Blueprint $table) {
                $table->dropColumn('titulo');
            });
        }
    }
};
