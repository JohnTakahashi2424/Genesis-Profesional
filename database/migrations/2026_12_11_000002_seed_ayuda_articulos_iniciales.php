<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Artículos iniciales reales para cada rol del portal (contenido no técnico).
     *
     * @return list<array{rol: string, seccion: string, titulo: string, contenido: string, orden: int}>
     */
    private function articulosIniciales(): array
    {
        return [
            // Compartidos por todos los roles
            [
                'rol' => 'todos',
                'seccion' => 'inicio',
                'titulo' => 'Cómo iniciar sesión con tu correo institucional',
                'contenido' => "1. Haz clic en \"Iniciar sesión\" desde la página principal.\n2. Escribe tu correo institucional @ugb.edu.sv en minúsculas y sin espacios.\n3. Ingresa tu contraseña y presiona \"Iniciar sesión\".\n\nSi todavía no tienes cuenta, selecciona \"Registrarse\": el sistema verificará que tu correo esté activo en el padrón de la universidad antes de habilitar el acceso.",
                'orden' => 1,
            ],
            [
                'rol' => 'todos',
                'seccion' => 'inicio',
                'titulo' => 'Cómo recuperar tu contraseña en 90 segundos',
                'contenido' => "1. En la ventana de inicio de sesión, haz clic en \"¿Olvidaste tu contraseña?\".\n2. Escribe tu correo @ugb.edu.sv y solicita el código de verificación.\n3. Revisa tu bandeja de entrada (y la carpeta de correo no deseado) para copiar el código de 6 dígitos.\n4. Ingrésalo antes de que venza el plazo de 1 minuto y 30 segundos y crea tu nueva contraseña.\n\nPor seguridad, si fallas varios intentos o el código vence, solicita uno nuevo.",
                'orden' => 2,
            ],

            // Estudiante / Pasante
            [
                'rol' => 'estudiante',
                'seccion' => 'inicio',
                'titulo' => 'Cómo funciona el resumen de las 4 fases en tu panel',
                'contenido' => "En la pantalla de Inicio verás el estado actual de tu pasantía dividido en 4 fases:\n- Fase 1 (Currículum): se completa cuando guardas tu CV.\n- Fase 2 (Aceptado): se habilita al contar con registro de pasantía y supervisor asignado.\n- Fase 3 (Prácticas): refleja el avance de tus reportes mensuales.\n- Fase 4 (Informe final): se marca al entregar y aprobar tu informe final.\n\nTambién puedes usar las tarjetas de \"Secciones de acceso rápido\" para ir directo a cada apartado.",
                'orden' => 3,
            ],
            [
                'rol' => 'estudiante',
                'seccion' => 'perfil',
                'titulo' => 'Cómo revisar tu perfil profesional',
                'contenido' => "1. Selecciona \"Mi perfil\" en el menú lateral o presiona \"ver mi perfil\" debajo de tu nombre.\n2. Allí verás tu información institucional, dirección, teléfono, educación, idiomas, conocimientos, logros y certificaciones sincronizadas desde tu Currículum.\n\nSi deseas actualizar alguno de esos datos, entra a \"Crear mi CV\" y guarda los cambios.",
                'orden' => 4,
            ],
            [
                'rol' => 'estudiante',
                'seccion' => 'perfil',
                'titulo' => 'Cómo crear y descargar tu Currículum (CV)',
                'contenido' => "1. Abre \"Crear mi CV\" en el menú lateral.\n2. Completa tu información personal, formación académica, habilidades, idiomas y experiencia.\n3. Presiona \"Guardar\" para almacenar tu CV en el portal.\n4. Puedes descargar el documento en PDF usando el botón de exportación con la plantilla institucional.",
                'orden' => 5,
            ],
            [
                'rol' => 'estudiante',
                'seccion' => 'perfil',
                'titulo' => 'Cómo registrar los enlaces de tu Portafolio',
                'contenido' => "1. Entra a \"Portafolio\" desde el menú lateral.\n2. Agrega tus enlaces profesionales de GitHub, LinkedIn y sitio web personal (opcionalmente con descripción).\n3. Guarda los cambios para que tu supervisor y vicedecano puedan consultarlos directamente desde tu expediente.",
                'orden' => 6,
            ],
            [
                'rol' => 'estudiante',
                'seccion' => 'reportes',
                'titulo' => 'Cómo enviar tus reportes mensuales e informe final',
                'contenido' => "1. Ingresa a \"Reportes\" en el menú lateral.\n2. Para un reporte mensual, selecciona el mes correspondiente, describe las actividades realizadas, adjunta tus evidencias y presiona guardar o enviar.\n3. Cuando concluyas tus prácticas, utiliza la opción \"Informe Final de Pasantía\" desde el panel o desde Reportes para subir tu documento final y anexos.",
                'orden' => 7,
            ],
            [
                'rol' => 'estudiante',
                'seccion' => 'historial',
                'titulo' => 'Cómo consultar tu Historial de progreso',
                'contenido' => "1. Abre \"Historial de progreso\" en el menú lateral.\n2. En el panel superior \"Indicadores\" puedes ver el resumen porcentual de tu avance y plegar o desplegar esa vista cuando lo necesites.\n3. Usa los filtros por estado para ubicar tus envíos aprobados o en revisión con su fecha exacta.",
                'orden' => 8,
            ],

            // Supervisor
            [
                'rol' => 'supervisor',
                'seccion' => 'panel',
                'titulo' => 'Qué muestra el Panel principal de supervisión',
                'contenido' => "El Panel principal resume en tiempo real a tus estudiantes asignados:\n- Estudiantes asignados: total de pasantes activos bajo tu cargo.\n- Estudiantes en proceso: pasantes que continúan realizando su pasantía.\n- Estudiantes que finalizaron: pasantes cuya pasantía ya fue completada.\n\nEl gráfico de dona refleja esas mismas proporciones en vivo y las tarjetas de \"Acceso rápido\" te llevan directo a cada sección.",
                'orden' => 3,
            ],
            [
                'rol' => 'supervisor',
                'seccion' => 'panel',
                'titulo' => 'Cómo cambiar o quitar tu foto de perfil',
                'contenido' => "1. Haz clic sobre tu avatar en la esquina superior derecha del panel.\n2. Selecciona una imagen en formato JPG, PNG o WEBP (tamaño máximo 2 MB) y confirma para guardarla.\n3. Si deseas removerla, presiona \"Quitar foto\" y confirma la acción.\n\nEsta foto también aparecerá junto a tu nombre en el portal.",
                'orden' => 4,
            ],
            [
                'rol' => 'supervisor',
                'seccion' => 'estudiantes',
                'titulo' => 'Cómo buscar y filtrar en Estudiantes asignados',
                'contenido' => "1. Entra a \"Estudiantes asignados\" en el menú lateral o desde Acceso rápido.\n2. Usa la \"Búsqueda rápida\" para localizar estudiantes por nombre o correo institucional.\n3. Combina los filtros de \"Área de pasantía\" y \"Fases\" para acotar la lista.\n4. Presiona \"ver detalles\" en cualquier fila para abrir el expediente individual.",
                'orden' => 5,
            ],
            [
                'rol' => 'supervisor',
                'seccion' => 'expediente',
                'titulo' => 'Cómo revisar el Expediente completo de un pasante',
                'contenido' => "Dentro del expediente verás la ficha del estudiante asignado:\n- Encabezado con supervisor asignado, empresa, área, fase actual y fecha de inicio.\n- Contacto y CV (educación, idiomas, conocimientos, certificados y logros).\n- Portafolio profesional con enlaces externos a GitHub, LinkedIn y web.\n- Historial de progreso agrupado por fecha con el estado real de reportes e informe final.\n\nUsa el botón \"Volver\" arriba a la izquierda para regresar a la lista conservando tus filtros y página.",
                'orden' => 6,
            ],

            // Vicedecano (también ve los artículos de 'supervisor' y 'todos')
            [
                'rol' => 'vice_decano',
                'seccion' => 'asignar',
                'titulo' => 'Cómo asignar o reasignar un pasante a un supervisor',
                'contenido' => "1. Selecciona \"Asignar pasantes\" en el menú lateral o desde el bloque de Gestión de Vicedecanato.\n2. Busca al estudiante activo por nombre, código o correo y selecciónalo.\n3. Elige al supervisor responsable, el área de pasantía (o elige \"Otro\" para escribir una nueva), escribe el nombre de la empresa y selecciona la fecha de inicio.\n4. Guarda el formulario. Si el estudiante ya tenía otro supervisor, el sistema te pedirá confirmar la reasignación.",
                'orden' => 7,
            ],
            [
                'rol' => 'vice_decano',
                'seccion' => 'estudiantes',
                'titulo' => 'Cómo filtrar estudiantes por supervisor en el panel',
                'contenido' => "Como vicedecano tienes visibilidad de todos los pasantes registrados en el sistema.\n\nEn \"Estudiantes asignados\", además de buscar por nombre, correo, área o fase, dispones del filtro de supervisor/encargado para revisar únicamente a los estudiantes asignados a un docente en particular.",
                'orden' => 8,
            ],
            [
                'rol' => 'vice_decano',
                'seccion' => 'usuarios',
                'titulo' => 'Cómo funciona la Gestión de usuarios y personal administrativo',
                'contenido' => "Desde la sección \"Usuarios\" (exclusiva de Vicedecanato) puedes:\n- Consultar las cuentas registradas filtrando por rol o estado y revisar si figuran en el padrón.\n- Activar o desactivar cuentas registrando un motivo obligatorio (con registro en auditoría).\n- Agregar o editar personal administrativo (supervisores o vicedecanos) validando su correo institucional @ugb.edu.sv.",
                'orden' => 9,
            ],
        ];
    }

    public function up(): void
    {
        if (! Schema::hasTable('ayuda_articulos')) {
            return;
        }

        $ahora = now();
        foreach ($this->articulosIniciales() as $articulo) {
            $existe = DB::table('ayuda_articulos')
                ->where('rol', $articulo['rol'])
                ->where('seccion', $articulo['seccion'])
                ->where('titulo', $articulo['titulo'])
                ->exists();

            if (! $existe) {
                DB::table('ayuda_articulos')->insert([
                    'rol' => $articulo['rol'],
                    'seccion' => $articulo['seccion'],
                    'titulo' => $articulo['titulo'],
                    'contenido' => $articulo['contenido'],
                    'orden' => $articulo['orden'],
                    'activo' => true,
                    'created_at' => $ahora,
                    'updated_at' => $ahora,
                ]);
            }
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('ayuda_articulos')) {
            return;
        }

        foreach ($this->articulosIniciales() as $articulo) {
            DB::table('ayuda_articulos')
                ->where('rol', $articulo['rol'])
                ->where('seccion', $articulo['seccion'])
                ->where('titulo', $articulo['titulo'])
                ->delete();
        }
    }
};
