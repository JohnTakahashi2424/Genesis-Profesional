<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('auditoria_usuarios')) {
            Schema::create('auditoria_usuarios', function (Blueprint $table) {
                $table->id();
                $table->foreignId('actor_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('objetivo_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('objetivo_personal_id')->nullable()->constrained('personal_administrativo')->nullOnDelete();
                $table->string('accion', 60);
                $table->text('valor_anterior')->nullable();
                $table->text('valor_nuevo')->nullable();
                $table->string('motivo', 255)->nullable();
                $table->string('ip', 45)->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['objetivo_user_id', 'created_at'], 'idx_auditoria_usuarios_objetivo_fecha');
                $table->index(['actor_user_id', 'created_at'], 'idx_auditoria_usuarios_actor_fecha');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('auditoria_usuarios');
    }
};
