<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Estudiante extends Model
{
    public const CONDICIONES_VALIDAS = [
        'estudiante',
        'egresado',
    ];

    protected $table = 'estudiantes';

    public $timestamps = true;

    protected $fillable = [
        'codigo_estudiante',
        'nombres',
        'apellidos',
        'genero',
        'estado_civil',
        'dui',
        'direccion',
        'fecha_nacimiento',
        'departamento_nacimiento',
        'municipio_nacimiento',
        'pais',
        'correo_principal',
        'correo_secundario',
        'telefono',
        'celular',
        'es_estudiante_activo',
        'condicion',
        'carrera',
    ];

    protected $casts = [
        'es_estudiante_activo' => 'boolean',
        'fecha_nacimiento' => 'date',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $estudiante): void {
            if ($estudiante->condicion === null) {
                return;
            }

            $limpia = strtolower(trim((string) $estudiante->condicion));
            if ($limpia === '') {
                $estudiante->condicion = null;

                return;
            }

            if (! in_array($limpia, self::CONDICIONES_VALIDAS, true)) {
                throw new \InvalidArgumentException("Condición académica inválida: {$limpia}. Valores permitidos: estudiante, egresado.");
            }

            $estudiante->condicion = $limpia;
        });
    }

    /**
     * Relación con la cuenta de usuario del sistema.
     */
    public function user()
    {
        return $this->hasOne(User::class, 'correo_institucional', 'correo_secundario');
    }
}
