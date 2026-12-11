<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Empresa extends Model
{
    protected $table = 'empresas';

    protected $fillable = [
        'nombre',
        'nombre_normalizado',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $empresa): void {
            $empresa->nombre = trim((string) preg_replace('/\s+/', ' ', (string) $empresa->nombre));
            $empresa->nombre_normalizado = self::normalizarNombre($empresa->nombre_normalizado ?: $empresa->nombre);
        });
    }

    public static function normalizarNombre(string $nombre): string
    {
        $colapsado = trim((string) preg_replace('/\s+/', ' ', $nombre));

        return mb_strtolower($colapsado, 'UTF-8');
    }

    public function pasantes(): HasMany
    {
        return $this->hasMany(Pasante::class, 'empresa_id', 'id');
    }
}
