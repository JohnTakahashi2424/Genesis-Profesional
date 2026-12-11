<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'nombres',
        'apellidos',
        'correo_institucional',
        'password',
        'rol',
        'estado',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'email_verificado_at' => 'datetime',
            'password_cambiada_at' => 'datetime',
        ];
    }

    /**
     * Relación con el registro de estudiante institucional.
     */
    public function estudiante()
    {
        return $this->hasOne(Estudiante::class, 'correo_secundario', 'correo_institucional');
    }

    /**
     * Relación con el proceso de pasantía del usuario.
     */
    public function pasante()
    {
        return $this->hasOne(Pasante::class, 'user_id', 'id');
    }

    /**
     * Foto de perfil almacenada en PostgreSQL (tabla separada fotos_perfil).
     */
    public function fotoPerfil()
    {
        return $this->hasOne(FotoPerfil::class, 'user_id', 'id');
    }

    /**
     * Relación con el historial de progreso del usuario web.
     */
    public function historialProgreso()
    {
        return $this->hasMany(HistorialProgreso::class, 'user_id', 'id');
    }

    /**
     * Relación con las notificaciones del usuario de la aplicación web.
     */
    public function notificaciones()
    {
        return $this->hasMany(Notificacion::class, 'user_id', 'id');
    }

    /**
     * Relación con los informes finales creados por el usuario/pasante.
     */
    public function informesFinales()
    {
        return $this->hasMany(InformeFinal::class, 'user_id', 'id');
    }

    /**
     * Relación con los enlaces de portafolio del usuario.
     */
    public function portafolios()
    {
        return $this->hasMany(Portafolio::class, 'usuario_id', 'id');
    }

    /**
     * Currículum vitae asociado al usuario.
     */
    public function curriculumVitae()
    {
        return $this->hasOne(CurriculumVitae::class, 'usuario_id', 'id');
    }

    /**
     * Relación con el registro de personal administrativo del usuario.
     */
    public function personalAdministrativo()
    {
        return $this->hasOne(PersonalAdministrativo::class, 'user_id', 'id');
    }
}
