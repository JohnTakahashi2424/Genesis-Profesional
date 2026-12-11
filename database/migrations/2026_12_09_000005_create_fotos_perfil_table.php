<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Crea la tabla fotos_perfil separada de users para almacenar imágenes binarias (bytea/blob)
     * sin afectar el rendimiento de JwtMiddleware en cada petición.
     */
    public function up(): void
    {
        if (!Schema::hasTable('fotos_perfil')) {
            Schema::create('fotos_perfil', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')
                    ->unique()
                    ->constrained('users')
                    ->cascadeOnDelete();
                $table->string('mime', 64);
                $table->binary('contenido');
                $table->unsignedInteger('tamano');
                $table->unsignedInteger('ancho');
                $table->unsignedInteger('alto');
                $table->string('hash', 64);
                $table->timestamps();
            });
        }
    }

    /**
     * Revierte la creación de fotos_perfil.
     */
    public function down(): void
    {
        Schema::dropIfExists('fotos_perfil');
    }
};
