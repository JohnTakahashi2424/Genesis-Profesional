<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Pasante extends Model
{
    protected $table = 'pasantes';

    public $timestamps = true;

    protected $fillable = [
        'user_id',
        'estudiante_id',
        'supervisor_id',
        'area',
        'tipo_pasantia',
        'estado',
        'fase_actual',
        'fase1_curriculum',
        'fase2_aceptado',
        'fase3_practicas',
        'fase4_informe_final',
        'horas_aprobadas',
    ];

    protected $casts = [
        'horas_aprobadas' => 'decimal:2',
    ];

    /**
     * Relación con la cuenta de usuario principal (User).
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /**
     * Relación con los datos académicos del estudiante (Estudiante).
     */
    public function estudiante(): BelongsTo
    {
        return $this->belongsTo(Estudiante::class, 'estudiante_id', 'id');
    }

    /**
     * Relación con el supervisor asignado (User).
     */
    public function supervisor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisor_id', 'id');
    }

    /**
     * Relación con los reportes creados por el pasante.
     */
    public function reportes(): HasMany
    {
        return $this->hasMany(Reporte::class, 'pasante_id', 'id');
    }

    /**
     * Relación con los informes finales creados por el pasante.
     */
    public function informesFinales(): HasMany
    {
        return $this->hasMany(InformeFinal::class, 'pasante_id', 'id');
    }

    /**
     * Currículum vitae asociado al usuario pasante.
     */
    public function curriculumVitae(): HasOne
    {
        return $this->hasOne(CurriculumVitae::class, 'usuario_id', 'user_id');
    }

    /**
     * Historial de asignaciones de supervisión del pasante.
     */
    public function asignacionesSupervision(): HasMany
    {
        return $this->hasMany(AsignacionSupervision::class, 'pasante_id', 'id');
    }

    /**
     * Asignación de supervisión actualmente activa.
     */
    public function asignacionActiva(): HasOne
    {
        return $this->hasOne(AsignacionSupervision::class, 'pasante_id', 'id')
            ->where('estado', 'activa')
            ->latest('id');
    }
}
