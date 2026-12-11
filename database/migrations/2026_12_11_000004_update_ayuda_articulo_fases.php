<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TITULO_FASES = 'Cómo funciona el resumen de las 4 fases en tu panel';

    private const CONTENIDO_NUEVO = "En la pantalla de Inicio verás el resumen \"Fases de mi pasantía:\" con las 4 etapas de tu proceso:\n"
        ."- Fase 1: Inicio — etapa inicial al comenzar tu registro de pasantía.\n"
        ."- Fase 2: Proceso — activa cuando ya enviaste al menos un reporte mensual.\n"
        ."- Fase 3: Informe final — activa cuando ya enviaste tu informe final para revisión.\n"
        ."- Fase 4: Finalizado — se completa cuando tu pasantía ha sido marcada como completada.\n\n"
        ."Cada tarjeta muestra su estado con color y texto:\n"
        ."- ✓ Completado (verde): fases anteriores ya superadas (o las 4 fases cuando tu pasantía finaliza).\n"
        ."- ✓ En proceso (naranja): la fase en la que te encuentras actualmente.\n"
        .'- ✓ Pendiente (gris): las fases que aún te faltan por alcanzar.';

    public function up(): void
    {
        if (! Schema::hasTable('ayuda_articulos')) {
            return;
        }

        DB::table('ayuda_articulos')
            ->where('rol', 'estudiante')
            ->where('seccion', 'inicio')
            ->where('titulo', self::TITULO_FASES)
            ->update([
                'contenido' => self::CONTENIDO_NUEVO,
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('ayuda_articulos')) {
            return;
        }

        DB::table('ayuda_articulos')
            ->where('rol', 'estudiante')
            ->where('seccion', 'inicio')
            ->where('titulo', self::TITULO_FASES)
            ->update([
                'contenido' => "En la pantalla de Inicio verás el estado actual de tu pasantía dividido en 4 fases:\n- Fase 1 (Currículum): se completa cuando guardas tu CV.\n- Fase 2 (Aceptado): se habilita al contar con registro de pasantía y supervisor asignado.\n- Fase 3 (Prácticas): refleja el avance de tus reportes mensuales.\n- Fase 4 (Informe final): se marca al entregar y aprobar tu informe final.\n\nTambién puedes usar las tarjetas de \"Secciones de acceso rápido\" para ir directo a cada apartado.",
                'updated_at' => now(),
            ]);
    }
};
