<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class AyudaArticulo extends Model
{
    use HasFactory;

    protected $table = 'ayuda_articulos';

    protected $fillable = [
        'rol',
        'seccion',
        'titulo',
        'contenido',
        'orden',
        'activo',
        'publico',
    ];

    protected $casts = [
        'orden' => 'integer',
        'activo' => 'boolean',
        'publico' => 'boolean',
    ];

    public function valoraciones(): HasMany
    {
        return $this->hasMany(AyudaValoracion::class, 'articulo_id');
    }
}
