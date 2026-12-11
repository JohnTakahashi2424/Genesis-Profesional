<?php

namespace App\Console\Commands;

use App\Models\AsignacionSupervision;
use App\Models\Pasante;
use App\Models\PersonalAdministrativo;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AsignacionesSincronizarCommand extends Command
{
    protected $signature = 'asignaciones:sincronizar';

    protected $description = 'Crea asignaciones activas faltantes a partir de pasantes.supervisor_id y reporta discrepancias entre asignaciones_supervision y pasantes.supervisor_id.';

    public function handle(): int
    {
        $creadas = 0;
        $omitidasSinSupervisorValido = 0;

        DB::transaction(function () use (&$creadas, &$omitidasSinSupervisorValido): void {
            $pasantesHuerfanos = Pasante::query()
                ->whereNotNull('supervisor_id')
                ->whereNotExists(function ($query): void {
                    $query->select(DB::raw(1))
                        ->from('asignaciones_supervision as a')
                        ->whereColumn('a.pasante_id', 'pasantes.id')
                        ->where('a.estado', 'activa');
                })
                ->lockForUpdate()
                ->get(['id', 'supervisor_id']);

            if ($pasantesHuerfanos->isEmpty()) {
                return;
            }

            $supervisorIds = $pasantesHuerfanos->pluck('supervisor_id')->unique()->values()->all();
            $supervisoresValidos = User::whereIn('id', $supervisorIds)->pluck('id')->all();
            $mapaFacultad = PersonalAdministrativo::whereIn('user_id', $supervisoresValidos)
                ->pluck('facultad', 'user_id');

            foreach ($pasantesHuerfanos as $pasante) {
                if (!in_array((int) $pasante->supervisor_id, $supervisoresValidos, true)) {
                    $omitidasSinSupervisorValido++;
                    continue;
                }

                AsignacionSupervision::create([
                    'pasante_id' => $pasante->id,
                    'supervisor_id' => $pasante->supervisor_id,
                    'asignado_por_id' => null,
                    'facultad' => $mapaFacultad[$pasante->supervisor_id] ?? null,
                    'estado' => 'activa',
                    'observaciones' => null,
                    'fecha_asignacion' => now(),
                ]);
                $creadas++;
            }
        });

        $discrepancias = DB::table('asignaciones_supervision as a')
            ->join('pasantes as p', 'p.id', '=', 'a.pasante_id')
            ->where('a.estado', 'activa')
            ->whereRaw('COALESCE(p.supervisor_id, 0) <> a.supervisor_id')
            ->select('a.id as asignacion_id', 'p.id as pasante_id', 'a.supervisor_id as supervisor_asignacion', 'p.supervisor_id as supervisor_pasante')
            ->get();

        $this->info("Asignaciones activas creadas: {$creadas}");

        if ($omitidasSinSupervisorValido > 0) {
            $this->warn("Pasantes omitidos porque supervisor_id no existe en users: {$omitidasSinSupervisorValido}");
        }

        if ($discrepancias->isNotEmpty()) {
            $this->warn("Discrepancias activas (asignaciones_supervision.supervisor_id != pasantes.supervisor_id): {$discrepancias->count()}");
            foreach ($discrepancias as $fila) {
                $this->line(" - asignacion_id={$fila->asignacion_id}, pasante_id={$fila->pasante_id}, asignacion_sup={$fila->supervisor_asignacion}, pasante_sup=" . ($fila->supervisor_pasante ?? 'NULL'));
            }
        } else {
            $this->info('Sin discrepancias entre asignaciones activas y pasantes.supervisor_id.');
        }

        return self::SUCCESS;
    }
}
