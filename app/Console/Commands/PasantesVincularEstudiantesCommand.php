<?php

namespace App\Console\Commands;

use App\Models\Estudiante;
use App\Models\Pasante;
use Illuminate\Console\Command;

class PasantesVincularEstudiantesCommand extends Command
{
    protected $signature = 'pasantes:vincular-estudiantes';

    protected $description = 'Llena pasantes.estudiante_id donde esté NULL vinculando por correo institucional o código de estudiante.';

    public function handle(): int
    {
        $vinculados = 0;
        $sinCambios = 0;
        $sinCoincidencia = 0;

        $totalYaVinculados = Pasante::whereNotNull('estudiante_id')->count();
        $sinCambios = $totalYaVinculados;

        $pendientes = Pasante::with('user:id,correo_institucional')
            ->whereNull('estudiante_id')
            ->orderBy('id')
            ->get();

        foreach ($pendientes as $pasante) {
            $correo = strtolower(trim((string) ($pasante->user?->correo_institucional ?? '')));
            $estudiante = null;

            if ($correo !== '') {
                $estudiante = Estudiante::query()
                    ->whereRaw("LOWER(TRIM(COALESCE(correo_secundario, ''))) = ?", [$correo])
                    ->orWhereRaw("LOWER(TRIM(COALESCE(correo_principal, ''))) = ?", [$correo])
                    ->orderByDesc('id')
                    ->first();

                if ($estudiante === null && str_ends_with($correo, '@ugb.edu.sv')) {
                    $prefijo = trim((string) strstr($correo, '@', true));
                    if ($prefijo !== '') {
                        $estudiante = Estudiante::query()
                            ->whereRaw("LOWER(TRIM(COALESCE(codigo_estudiante, ''))) = ?", [$prefijo])
                            ->orderByDesc('id')
                            ->first();
                    }
                }
            }

            if ($estudiante === null) {
                $sinCoincidencia++;

                continue;
            }

            $pasante->estudiante_id = $estudiante->id;
            $pasante->save();
            $vinculados++;
        }

        $total = $sinCambios + $pendientes->count();
        $this->info("Pasantes revisados: {$total}");
        $this->line("- Ya tenían estudiante_id: {$sinCambios}");
        $this->line("- Vinculados ahora: {$vinculados}");
        $this->line("- Sin coincidencia en estudiantes: {$sinCoincidencia}");

        return self::SUCCESS;
    }
}
