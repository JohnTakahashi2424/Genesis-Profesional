<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AyudaValoracion extends Model
{
    use HasFactory;

    protected $table = 'ayuda_valoraciones';

    protected $fillable = [
        'articulo_id',
        'user_id',
        'util',
    ];

    protected $casts = [
        'articulo_id' => 'integer',
        'user_id' => 'integer',
        'util' => 'boolean',
    ];

    public function articulo(): BelongsTo
    {
        return $this->belongsTo(AyudaArticulo::class, 'articulo_id');
    }

    public function usuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
