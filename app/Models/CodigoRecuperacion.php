<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class CodigoRecuperacion extends Model
{
    public const MAX_INTENTOS = 5;
    public const SEGUNDOS_VIGENCIA = 90;

    protected $table = 'codigos_recuperacion';

    protected $fillable = [
        'correo',
        'proposito',
        'codigo',
        'intentos',
        'utilizado',
        'expira_en',
    ];

    protected function casts(): array
    {
        return [
            'utilizado' => 'boolean',
            'intentos' => 'integer',
            'expira_en' => 'datetime',
        ];
    }

    /**
     * Comprobar si el código está vigente y no ha sido consumido ni bloqueado por intentos.
     */
    public function esValido(): bool
    {
        return !$this->utilizado
            && $this->expira_en !== null
            && $this->expira_en->isFuture()
            && $this->intentos < self::MAX_INTENTOS;
    }

    /**
     * Generar un código único de 6 dígitos para un correo y propósito,
     * guardando únicamente su hash en BD y devolviendo el registro junto al código plano.
     *
     * @return array{registro: self, codigo_plano: string}
     */
    public static function generarParaCorreo(string $correo, string $proposito = 'recuperacion'): array
    {
        $correoNorm = strtolower(trim($correo));

        return DB::transaction(function () use ($correoNorm, $proposito) {
            self::where('correo', $correoNorm)
                ->where('proposito', $proposito)
                ->where('utilizado', false)
                ->update(['utilizado' => true]);

            $codigoPlano = sprintf('%06d', random_int(100000, 999999));

            $registro = self::create([
                'correo' => $correoNorm,
                'proposito' => $proposito,
                'codigo' => Hash::make($codigoPlano),
                'intentos' => 0,
                'utilizado' => false,
                'expira_en' => Carbon::now()->addSeconds(self::SEGUNDOS_VIGENCIA),
            ]);

            return [
                'registro' => $registro,
                'codigo_plano' => $codigoPlano,
            ];
        });
    }

    /**
     * Evalúa un código en su propia transacción con bloqueo pesimista para garantizar
     * que todo intento fallido quede persistido aunque el controlador responda 422.
     *
     * @return array{valido: bool, motivo: string, registro?: self}
     */
    public static function verificarCodigoAtomico(string $correo, string $codigoIngresado, string $proposito = 'recuperacion'): array
    {
        $correoNorm = strtolower(trim($correo));
        $codigoLimpio = trim($codigoIngresado);

        return DB::transaction(function () use ($correoNorm, $codigoLimpio, $proposito) {
            $registro = self::where('correo', $correoNorm)
                ->where('proposito', $proposito)
                ->where('utilizado', false)
                ->latest('id')
                ->lockForUpdate()
                ->first();

            if ($registro === null) {
                return ['valido' => false, 'motivo' => 'inexistente'];
            }

            if (!$registro->esValido()) {
                $registro->utilizado = true;
                $registro->save();

                return ['valido' => false, 'motivo' => 'expirado'];
            }

            if (!Hash::check($codigoLimpio, (string) $registro->codigo)) {
                $registro->intentos = (int) $registro->intentos + 1;
                if ($registro->intentos >= self::MAX_INTENTOS) {
                    $registro->utilizado = true;
                }
                $registro->save();

                return [
                    'valido' => false,
                    'motivo' => $registro->intentos >= self::MAX_INTENTOS ? 'agotado' : 'incorrecto',
                ];
            }

            return [
                'valido' => true,
                'motivo' => 'ok',
                'registro' => $registro,
            ];
        });
    }

    /**
     * Consume el registro dentro de una transacción abierta (p. ej. creación de usuario o cambio de contraseña).
     */
    public static function consumirBloqueado(int $registroId, string $correo, string $proposito): bool
    {
        $registro = self::whereKey($registroId)
            ->where('correo', strtolower(trim($correo)))
            ->where('proposito', $proposito)
            ->where('utilizado', false)
            ->lockForUpdate()
            ->first();

        if ($registro === null || !$registro->esValido()) {
            return false;
        }

        $registro->utilizado = true;
        return $registro->save();
    }
}
