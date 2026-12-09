<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Agrega tablas cache/cache_locks, columnas de verificación y cambio de contraseña
     * en users, y hardening de códigos de un solo uso con propósito y hash.
     */
    public function up(): void
    {
        if (!Schema::hasTable('cache')) {
            Schema::create('cache', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->mediumText('value');
                $table->integer('expiration');
            });
        }

        if (!Schema::hasTable('cache_locks')) {
            Schema::create('cache_locks', function (Blueprint $table) {
                $table->string('key')->primary();
                $table->string('owner');
                $table->integer('expiration');
            });
        }

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                if (!Schema::hasColumn('users', 'email_verificado_at')) {
                    $table->timestamp('email_verificado_at')->nullable()->after('estado');
                }
                if (!Schema::hasColumn('users', 'password_cambiada_at')) {
                    $table->timestamp('password_cambiada_at')->nullable()->after('email_verificado_at');
                }
            });
        }

        if (Schema::hasTable('codigos_recuperacion')) {
            Schema::table('codigos_recuperacion', function (Blueprint $table) {
                if (!Schema::hasColumn('codigos_recuperacion', 'proposito')) {
                    $table->string('proposito', 30)->default('recuperacion')->after('correo');
                    $table->index(['correo', 'proposito', 'utilizado'], 'idx_codigos_correo_prop_uso');
                }
                $table->string('codigo', 255)->change();
            });

            // Invalidar códigos antiguos en texto plano antes de exigir Hash::check
            DB::table('codigos_recuperacion')
                ->where('utilizado', false)
                ->update(['utilizado' => true]);
        }
    }

    /**
     * Revierte únicamente lo creado en esta migración.
     */
    public function down(): void
    {
        if (Schema::hasTable('codigos_recuperacion')) {
            Schema::table('codigos_recuperacion', function (Blueprint $table) {
                if (Schema::hasColumn('codigos_recuperacion', 'proposito')) {
                    $table->dropIndex('idx_codigos_correo_prop_uso');
                    $table->dropColumn('proposito');
                }
            });
        }

        if (Schema::hasTable('users')) {
            Schema::table('users', function (Blueprint $table) {
                $cols = array_values(array_filter(
                    ['email_verificado_at', 'password_cambiada_at'],
                    static fn (string $col): bool => Schema::hasColumn('users', $col)
                ));
                if (!empty($cols)) {
                    $table->dropColumn($cols);
                }
            });
        }

        Schema::dropIfExists('cache_locks');
        Schema::dropIfExists('cache');
    }
};
