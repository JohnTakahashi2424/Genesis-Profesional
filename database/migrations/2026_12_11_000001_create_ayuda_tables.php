<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('ayuda_articulos')) {
            Schema::create('ayuda_articulos', function (Blueprint $table) {
                $table->id();
                $table->string('rol', 20);
                $table->string('seccion', 30);
                $table->string('titulo', 150);
                $table->text('contenido');
                $table->integer('orden')->default(1);
                $table->boolean('activo')->default(true);
                $table->timestamps();

                $table->index(['rol', 'seccion', 'orden'], 'idx_ayuda_articulos_rol_seccion_orden');
            });
        }

        if (! Schema::hasTable('ayuda_valoraciones')) {
            Schema::create('ayuda_valoraciones', function (Blueprint $table) {
                $table->id();
                $table->foreignId('articulo_id')->constrained('ayuda_articulos')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->boolean('util');
                $table->timestamps();

                $table->unique(['articulo_id', 'user_id'], 'uq_ayuda_valoraciones_articulo_user');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ayuda_valoraciones');
        Schema::dropIfExists('ayuda_articulos');
    }
};
