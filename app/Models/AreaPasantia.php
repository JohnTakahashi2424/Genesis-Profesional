<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AreaPasantia extends Model
{
    protected $table = 'areas_pasantia';

    protected $fillable = [
        'codigo',
        'nombre',
        'orden',
        'activo',
    ];

    protected $casts = [
        'orden' => 'integer',
        'activo' => 'boolean',
    ];
}
