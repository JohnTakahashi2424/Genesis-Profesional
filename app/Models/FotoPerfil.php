<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class FotoPerfil extends Model
{
    protected $table = 'fotos_perfil';

    public $timestamps = true;

    protected $fillable = [
        'user_id',
        'mime',
        'contenido',
        'tamano',
        'ancho',
        'alto',
        'hash',
    ];

    protected $hidden = [
        'contenido',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    public function version(): string
    {
        $hashCorto = substr((string) $this->hash, 0, 12);
        if ($hashCorto !== '') {
            return $hashCorto;
        }

        return (string) ($this->updated_at?->timestamp ?? 1);
    }

    public function urlVersionada(): string
    {
        return '/api/perfil/foto/' . $this->user_id . '?v=' . $this->version();
    }

    /**
     * Extrae el contenido binario independientemente de si PDO devuelve stream (PostgreSQL bytea)
     * o string binario (SQLite blob / fallback).
     */
    public function extraerContenidoBinario(): string
    {
        $raw = $this->contenido;

        if (is_resource($raw)) {
            rewind($raw);
            $bytes = stream_get_contents($raw);

            return is_string($bytes) ? $bytes : '';
        }

        if (is_string($raw)) {
            if (str_starts_with($raw, '\\x') && ctype_xdigit(substr($raw, 2))) {
                $decoded = hex2bin(substr($raw, 2));
                if ($decoded !== false) {
                    return $decoded;
                }
            }

            return $raw;
        }

        return '';
    }

    /**
     * Guarda o actualiza la foto vinculando el campo binario mediante PDO::PARAM_LOB
     * para compatibilidad segura entre PostgreSQL (bytea) y SQLite (blob).
     */
    public static function guardarParaUsuario(
        int $userId,
        string $mime,
        string $bytes,
        int $ancho,
        int $alto,
        string $hash
    ): self {
        $tamano = strlen($bytes);
        $ahora = now()->toDateTimeString();

        DB::transaction(function () use ($userId, $mime, $bytes, $tamano, $ancho, $alto, $hash, $ahora): void {
            $existe = DB::table('fotos_perfil')->where('user_id', $userId)->exists();
            $pdo = DB::connection()->getPdo();
            $stream = fopen('php://temp', 'r+b');
            if ($stream === false) {
                throw new \RuntimeException('No se pudo inicializar flujo binario temporal.');
            }

            try {
                fwrite($stream, $bytes);
                rewind($stream);

                if ($existe) {
                    $stmt = $pdo->prepare(
                        'UPDATE fotos_perfil SET mime = ?, contenido = ?, tamano = ?, ancho = ?, alto = ?, hash = ?, updated_at = ? WHERE user_id = ?'
                    );
                    $stmt->bindValue(1, $mime, \PDO::PARAM_STR);
                    $stmt->bindValue(2, $stream, \PDO::PARAM_LOB);
                    $stmt->bindValue(3, $tamano, \PDO::PARAM_INT);
                    $stmt->bindValue(4, $ancho, \PDO::PARAM_INT);
                    $stmt->bindValue(5, $alto, \PDO::PARAM_INT);
                    $stmt->bindValue(6, $hash, \PDO::PARAM_STR);
                    $stmt->bindValue(7, $ahora, \PDO::PARAM_STR);
                    $stmt->bindValue(8, $userId, \PDO::PARAM_INT);
                    $stmt->execute();
                } else {
                    $stmt = $pdo->prepare(
                        'INSERT INTO fotos_perfil (user_id, mime, contenido, tamano, ancho, alto, hash, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
                    );
                    $stmt->bindValue(1, $userId, \PDO::PARAM_INT);
                    $stmt->bindValue(2, $mime, \PDO::PARAM_STR);
                    $stmt->bindValue(3, $stream, \PDO::PARAM_LOB);
                    $stmt->bindValue(4, $tamano, \PDO::PARAM_INT);
                    $stmt->bindValue(5, $ancho, \PDO::PARAM_INT);
                    $stmt->bindValue(6, $alto, \PDO::PARAM_INT);
                    $stmt->bindValue(7, $hash, \PDO::PARAM_STR);
                    $stmt->bindValue(8, $ahora, \PDO::PARAM_STR);
                    $stmt->bindValue(9, $ahora, \PDO::PARAM_STR);
                    $stmt->execute();
                }
            } finally {
                fclose($stream);
            }
        });

        return self::select(['id', 'user_id', 'mime', 'tamano', 'ancho', 'alto', 'hash', 'created_at', 'updated_at'])
            ->where('user_id', $userId)
            ->firstOrFail();
    }
}
