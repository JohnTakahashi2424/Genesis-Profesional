<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AsignacionSupervision extends Model
{
    protected $table = 'asignaciones_supervision';

    public $timestamps = true;

    protected $fillable = [
        'pasante_id',
        'supervisor_id',
        'asignado_por_id',
        'facultad',
        'estado',
        'observaciones',
        'fecha_asignacion',
    ];

    protected $casts = [
        'fecha_asignacion' => 'datetime',
    ];

    /**
     * Pasante incluido en la asignación.
     */
    public function pasante(): BelongsTo
    {
        return $this->belongsTo(Pasante::class, 'pasante_id', 'id');
    }

    /**
     * Supervisor responsable (usuario en users).
     */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id', 'id');
    }

    /**
     * Vicedecano o administrador que realizó la asignación.
     */
    public function asignadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asignado_por_id', 'id');
    }
}
