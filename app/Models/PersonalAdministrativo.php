<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PersonalAdministrativo extends Model
{
    protected $table = 'personal_administrativo';

    public $timestamps = true;

    protected $fillable = [
        'user_id',
        'titulo',
        'nombres',
        'apellidos',
        'correo_institucional',
        'password',
        'cargo',
        'rol',
        'estado',
        'telefono',
        'direccion',
        'facultad',
    ];

    protected $hidden = [
        'password',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
        ];
    }

    /**
     * Usuario del sistema vinculado a este miembro de personal administrativo.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /**
     * Un supervisor puede supervisar a múltiples pasantes mediante su user_id.
     */
    public function pasantes(): HasMany
    {
        return $this->hasMany(Pasante::class, 'supervisor_id', 'user_id');
    }

    /**
     * Historial de asignaciones de supervisión registradas para este supervisor.
     */
    public function asignacionesSupervision(): HasMany
    {
        return $this->hasMany(AsignacionSupervision::class, 'supervisor_id', 'user_id');
    }
}
