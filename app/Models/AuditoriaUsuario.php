<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AuditoriaUsuario extends Model
{
    use HasFactory;

    protected $table = 'auditoria_usuarios';

    public $timestamps = false;

    protected $fillable = [
        'actor_user_id',
        'objetivo_user_id',
        'objetivo_personal_id',
        'accion',
        'valor_anterior',
        'valor_nuevo',
        'motivo',
        'ip',
        'created_at',
    ];

    protected $casts = [
        'actor_user_id' => 'integer',
        'objetivo_user_id' => 'integer',
        'objetivo_personal_id' => 'integer',
        'valor_anterior' => 'array',
        'valor_nuevo' => 'array',
        'created_at' => 'datetime',
    ];

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_user_id');
    }

    public function objetivoUsuario(): BelongsTo
    {
        return $this->belongsTo(User::class, 'objetivo_user_id');
    }

    public function objetivoPersonal(): BelongsTo
    {
        return $this->belongsTo(PersonalAdministrativo::class, 'objetivo_personal_id');
    }
}
