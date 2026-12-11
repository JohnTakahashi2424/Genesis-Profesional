<?php

namespace App\Console\Commands;

use App\Models\PersonalAdministrativo;
use App\Models\User;
use Illuminate\Console\Command;

class VincularPersonalAdministrativoCommand extends Command
{
    protected $signature = 'personal:vincular-usuarios';

    protected $description = 'Vincula personal_administrativo.user_id por correo institucional sin distinguir mayúsculas ni espacios.';

    public function handle(): int
    {
        $vinculados = 0;
        $sinCambios = 0;
        $sinCuenta = 0;

        $registros = PersonalAdministrativo::orderBy('id')->get();

        foreach ($registros as $personal) {
            $correoNormalizado = strtolower(trim((string) $personal->correo_institucional));
            $user = $correoNormalizado !== ''
                ? User::whereRaw('LOWER(TRIM(correo_institucional)) = ?', [$correoNormalizado])->first()
                : null;

            if ($user === null) {
                if ($personal->user_id !== null) {
                    $personal->user_id = null;
                    $personal->save();
                }
                $sinCuenta++;
                continue;
            }

            if ((int) $personal->user_id === (int) $user->id) {
                $sinCambios++;
                continue;
            }

            $personal->user_id = $user->id;
            $personal->save();
            $vinculados++;
        }

        $this->info("personal_administrativo revisados: {$registros->count()}");
        $this->line("- Vinculados/actualizados: {$vinculados}");
        $this->line("- Ya vinculados (sin cambios): {$sinCambios}");
        $this->line("- Sin cuenta en users (user_id = NULL): {$sinCuenta}");

        return self::SUCCESS;
    }
}
