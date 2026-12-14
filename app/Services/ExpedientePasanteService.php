<?php

namespace App\Services;

use App\Models\AreaPasantia;
use App\Models\CurriculumVitae;
use App\Models\Estudiante;
use App\Models\FotoPerfil;
use App\Models\InformeFinal;
use App\Models\Pasante;
use App\Models\Portafolio;
use App\Models\Reporte;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ExpedientePasanteService
{
    public const SIN_DATO = 'Sin dato';

    /**
     * Catálogo fijo de las 4 fases de supervisión (Decisión 4).
     */
    public const CATALOGO_FASES = [
        'fase_1' => [
            'codigo' => 'fase_1',
            'numero' => 1,
            'nombre' => 'Inicio',
            'etiqueta' => 'Fase 1: Inicio',
        ],
        'fase_2' => [
            'codigo' => 'fase_2',
            'numero' => 2,
            'nombre' => 'Proceso',
            'etiqueta' => 'Fase 2: Proceso',
        ],
        'fase_3' => [
            'codigo' => 'fase_3',
            'numero' => 3,
            'nombre' => 'Informe final',
            'etiqueta' => 'Fase 3: Informe final',
        ],
        'fase_4' => [
            'codigo' => 'fase_4',
            'numero' => 4,
            'nombre' => 'Finalizado',
            'etiqueta' => 'Fase 4: Finalizado',
        ],
    ];

    /**
     * Estados válidos para considerar un informe final enviado y aún no aprobado.
     */
    public const ESTADOS_INFORME_EN_REVISION = [
        'enviado',
        'en revisión',
        'en revision',
        'observado',
    ];

    /**
     * Devuelve el catálogo ordenado de fases de supervisión.
     *
     * @return array<int, array{codigo: string, numero: int, nombre: string, etiqueta: string}>
     */
    public function catalogoFases(): array
    {
        return array_values(self::CATALOGO_FASES);
    }

    /**
     * Normaliza espacios en un nombre de área (trim + colapsar espacios internos).
     */
    public function normalizarTextoArea(string $valor): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $valor));
    }

    /**
     * Devuelve las áreas activas del catálogo ordenadas para selección y filtros.
     */
    public function areasActivas(): Collection
    {
        return AreaPasantia::query()
            ->where('activo', true)
            ->orderBy('orden')
            ->orderBy('id')
            ->get(['id', 'codigo', 'nombre', 'orden']);
    }

    /**
     * Devuelve áreas "Otro" personalizadas registradas en pasantes agrupadas sin distinguir
     * mayúsculas ni espacios, excluyendo las que coinciden con el catálogo.
     *
     * @return list<string>
     */
    public function areasPersonalizadasExistentes(?Collection $catalogo = null): array
    {
        $catalogo ??= $this->areasActivas();
        $nombresCatalogo = $catalogo
            ->flatMap(fn (AreaPasantia $area) => [
                mb_strtolower($this->normalizarTextoArea((string) $area->nombre), 'UTF-8'),
                mb_strtolower($this->normalizarTextoArea((string) $area->codigo), 'UTF-8'),
            ])
            ->filter()
            ->unique()
            ->all();

        $brutas = DB::table('pasantes')
            ->whereNotNull('area_otro')
            ->whereRaw("TRIM(area_otro) <> ''")
            ->orderBy('id')
            ->pluck('area_otro');

        $grupos = [];

        foreach ($brutas as $valor) {
            $limpia = $this->normalizarTextoArea((string) $valor);
            if ($limpia === '') {
                continue;
            }
            $clave = mb_strtolower($limpia, 'UTF-8');
            if (in_array($clave, $nombresCatalogo, true)) {
                continue;
            }
            if (! isset($grupos[$clave])) {
                $grupos[$clave] = $limpia;
            } elseif (preg_match('/\p{Lu}/u', $limpia) && ! preg_match('/\p{Lu}/u', $grupos[$clave])) {
                // Si una variante tiene mayúsculas iniciales (ej. "DevOps" vs "devops"), se prefiere como etiqueta visible.
                $grupos[$clave] = $limpia;
            }
        }

        $resultado = array_values($grupos);
        usort($resultado, static fn (string $a, string $b): int => strcasecmp($a, $b));

        return $resultado;
    }

    /**
     * Opciones combinadas para el filtro de área (catálogo + "Otro" existentes en la base).
     *
     * @return list<array{valor: string, etiqueta: string, tipo: string, area_id: ?int}>
     */
    public function areasParaFiltro(): array
    {
        $catalogo = $this->areasActivas();
        $opciones = [];

        foreach ($catalogo as $area) {
            $opciones[] = [
                'valor' => $area->nombre,
                'etiqueta' => $area->nombre,
                'tipo' => 'catalogo',
                'area_id' => (int) $area->id,
            ];
        }

        foreach ($this->areasPersonalizadasExistentes($catalogo) as $custom) {
            $opciones[] = [
                'valor' => $custom,
                'etiqueta' => $custom,
                'tipo' => 'otro',
                'area_id' => null,
            ];
        }

        return $opciones;
    }

    /**
     * Resuelve una fase enviada por query string (p. ej. "fase_2" o "2").
     * Retorna null si viene vacío / "todos", o false si es un valor inválido.
     */
    public function resolverFiltroFase(?string $valor): array|null|false
    {
        $limpio = trim((string) $valor);
        if ($limpio === '' || mb_strtolower($limpio, 'UTF-8') === 'todos') {
            return null;
        }

        $clave = mb_strtolower($limpio, 'UTF-8');
        if (isset(self::CATALOGO_FASES[$clave])) {
            return self::CATALOGO_FASES[$clave];
        }

        foreach (self::CATALOGO_FASES as $fase) {
            if ((string) $fase['numero'] === $clave || mb_strtolower($fase['etiqueta'], 'UTF-8') === $clave) {
                return $fase;
            }
        }

        return false;
    }

    /**
     * Resuelve un área enviada por query string comparando contra el catálogo
     * o contra áreas personalizadas (area_otro) existentes en pasantes.
     *
     * @return array{tipo: string, area?: AreaPasantia, nombre?: string}|null|false
     */
    public function resolverFiltroArea(?string $valor): array|null|false
    {
        $limpio = $this->normalizarTextoArea((string) $valor);
        if ($limpio === '' || mb_strtolower($limpio, 'UTF-8') === 'todos') {
            return null;
        }

        $normalizado = mb_strtolower($limpio, 'UTF-8');
        $catalogo = $this->areasActivas();

        $encontrada = $catalogo->first(function (AreaPasantia $area) use ($normalizado): bool {
            return mb_strtolower($this->normalizarTextoArea((string) $area->codigo), 'UTF-8') === $normalizado
                || mb_strtolower($this->normalizarTextoArea((string) $area->nombre), 'UTF-8') === $normalizado;
        });

        if ($encontrada !== null) {
            return ['tipo' => 'catalogo', 'area' => $encontrada];
        }

        foreach ($this->areasPersonalizadasExistentes($catalogo) as $custom) {
            if (mb_strtolower($custom, 'UTF-8') === $normalizado) {
                return ['tipo' => 'otro', 'nombre' => $custom];
            }
        }

        return false;
    }

    /**
     * Aplica el filtro SQL de área sobre pasantes (catálogo via area_id o area_otro).
     */
    public function aplicarFiltroAreaSql(Builder $query, array $areaFiltro, string $tablaPasantes = 'pasantes'): void
    {
        $exprAreaOtro = DB::getDriverName() === 'pgsql'
            ? "LOWER(REGEXP_REPLACE(TRIM(COALESCE({$tablaPasantes}.area_otro, '')), '\\s+', ' ', 'g'))"
            : "LOWER(TRIM(COALESCE({$tablaPasantes}.area_otro, '')))";

        if ($areaFiltro['tipo'] === 'catalogo' && isset($areaFiltro['area'])) {
            /** @var AreaPasantia $area */
            $area = $areaFiltro['area'];
            $nombreLower = mb_strtolower($this->normalizarTextoArea((string) $area->nombre), 'UTF-8');
            $codigoLower = mb_strtolower($this->normalizarTextoArea((string) $area->codigo), 'UTF-8');

            $query->where(function (Builder $q) use ($tablaPasantes, $area, $exprAreaOtro, $nombreLower, $codigoLower): void {
                $q->where("{$tablaPasantes}.area_id", '=', (int) $area->id)
                    ->orWhereRaw("({$tablaPasantes}.area_id IS NULL AND {$exprAreaOtro} IN (?, ?))", [
                        $nombreLower,
                        $codigoLower,
                    ]);
            });

            return;
        }

        $customLower = mb_strtolower($this->normalizarTextoArea((string) ($areaFiltro['nombre'] ?? '')), 'UTF-8');
        $query->whereRaw("{$tablaPasantes}.area_id IS NULL AND {$exprAreaOtro} = ?", [$customLower]);
    }

    /**
     * Subconsulta EXISTS SQL para verificar si el pasante tiene un informe final enviado no aprobado.
     */
    public function sqlExisteInformePendiente(string $tablaPasantes = 'pasantes'): string
    {
        $estadosSql = "'".implode("','", self::ESTADOS_INFORME_EN_REVISION)."'";

        return "EXISTS (SELECT 1 FROM informes_finales i WHERE i.pasante_id = {$tablaPasantes}.id AND LOWER(TRIM(COALESCE(i.estado, ''))) IN ({$estadosSql}))";
    }

    /**
     * Subconsulta EXISTS SQL para verificar si el pasante tiene al menos un reporte enviado.
     */
    public function sqlExisteReporteEnviado(string $tablaPasantes = 'pasantes'): string
    {
        return "EXISTS (SELECT 1 FROM reportes rep WHERE rep.pasante_id = {$tablaPasantes}.id AND TRIM(COALESCE(rep.estado, '')) <> '' AND LOWER(TRIM(rep.estado)) <> 'borrador')";
    }

    /**
     * Expresión SQL CASE que replica exactamente el cálculo de fase de supervisión.
     */
    public function sqlCodigoFase(string $tablaPasantes = 'pasantes'): string
    {
        $informeSql = $this->sqlExisteInformePendiente($tablaPasantes);
        $reporteSql = $this->sqlExisteReporteEnviado($tablaPasantes);

        return "CASE
            WHEN LOWER(TRIM(COALESCE({$tablaPasantes}.estado, ''))) = 'completada' THEN 'fase_4'
            WHEN {$informeSql} THEN 'fase_3'
            WHEN {$reporteSql} THEN 'fase_2'
            ELSE 'fase_1'
        END";
    }

    /**
     * Aplica sobre el query SQL el filtro exacto por código de fase.
     */
    public function aplicarFiltroFaseSql(Builder $query, string $codigoFase, string $tablaPasantes = 'pasantes'): void
    {
        $informeSql = $this->sqlExisteInformePendiente($tablaPasantes);
        $reporteSql = $this->sqlExisteReporteEnviado($tablaPasantes);
        $completadaSql = "LOWER(TRIM(COALESCE({$tablaPasantes}.estado, ''))) = 'completada'";

        match ($codigoFase) {
            'fase_4' => $query->whereRaw($completadaSql),
            'fase_3' => $query->whereRaw("NOT ({$completadaSql}) AND {$informeSql}"),
            'fase_2' => $query->whereRaw("NOT ({$completadaSql}) AND NOT ({$informeSql}) AND {$reporteSql}"),
            default => $query->whereRaw("NOT ({$completadaSql}) AND NOT ({$informeSql}) AND NOT ({$reporteSql})"),
        };
    }

    /**
     * Calcula la fase de supervisión vigente para un pasante en un único lugar (Decisión 4).
     *
     * @return array{codigo: string, etiqueta: string}
     */
    public function calcularFase(
        Pasante $pasante,
        bool $tieneInformePendiente,
        bool $tieneReporteEnviado
    ): array {
        $estado = mb_strtolower(trim((string) $pasante->estado), 'UTF-8');

        if ($estado === 'completada') {
            $fase = self::CATALOGO_FASES['fase_4'];
        } elseif ($tieneInformePendiente) {
            $fase = self::CATALOGO_FASES['fase_3'];
        } elseif ($tieneReporteEnviado) {
            $fase = self::CATALOGO_FASES['fase_2'];
        } else {
            $fase = self::CATALOGO_FASES['fase_1'];
        }

        return [
            'codigo' => $fase['codigo'],
            'etiqueta' => $fase['etiqueta'],
        ];
    }

    /**
     * Calcula la fase vigente y el desglose de las 4 fases para el panel del pasante
     * utilizando la misma regla única de supervisión.
     *
     * @return array{
     *     fase_vigente: array{codigo: string, etiqueta: string, numero: int, finalizado: bool},
     *     fases: array<string, array{codigo: string, numero: int, nombre: string, etiqueta: string, estado: string}>
     * }
     */
    public function calcularDetalleFasesPanel(Pasante $pasante): array
    {
        $estadosInforme = array_map(
            static fn (string $estado): string => mb_strtolower(trim($estado), 'UTF-8'),
            self::ESTADOS_INFORME_EN_REVISION
        );

        $tieneInformePendiente = InformeFinal::query()
            ->where('pasante_id', $pasante->id)
            ->whereIn(DB::raw("LOWER(TRIM(COALESCE(estado, '')))"), $estadosInforme)
            ->exists();

        $tieneReporteEnviado = Reporte::query()
            ->where('pasante_id', $pasante->id)
            ->whereRaw("TRIM(COALESCE(estado, '')) <> ''")
            ->whereRaw("LOWER(TRIM(estado)) <> 'borrador'")
            ->exists();

        $faseVigente = $this->calcularFase($pasante, $tieneInformePendiente, $tieneReporteEnviado);
        $finalizado = mb_strtolower(trim((string) $pasante->estado), 'UTF-8') === 'completada';
        $numeroActual = (int) (self::CATALOGO_FASES[$faseVigente['codigo']]['numero'] ?? 1);

        $fases = [];
        foreach (self::CATALOGO_FASES as $codigo => $meta) {
            $numero = (int) $meta['numero'];
            $estadoCard = match (true) {
                $finalizado => 'completado',
                $numero < $numeroActual => 'completado',
                $numero === $numeroActual => 'en_proceso',
                default => 'pendiente',
            };

            $fases[$codigo] = [
                'codigo' => $meta['codigo'],
                'numero' => $numero,
                'nombre' => $meta['etiqueta'],
                'etiqueta' => $meta['etiqueta'],
                'estado' => $estadoCard,
            ];
        }

        return [
            'fase_vigente' => [
                'codigo' => $faseVigente['codigo'],
                'etiqueta' => $faseVigente['etiqueta'],
                'numero' => $numeroActual,
                'finalizado' => $finalizado,
            ],
            'fases' => $fases,
        ];
    }

    /**
     * Resuelve el área de pasantía desde pasantes.area_id o pasantes.area_otro (Decisión 2 nueva).
     */
    public function calcularArea(Pasante $pasante): string
    {
        if ($pasante->area_id !== null && $pasante->areaPasantia !== null) {
            $nombreCatalogo = $this->normalizarTextoArea((string) $pasante->areaPasantia->nombre);
            if ($nombreCatalogo !== '') {
                return $nombreCatalogo;
            }
        }

        $areaOtro = $this->normalizarTextoArea((string) ($pasante->area_otro ?? ''));

        return $areaOtro !== '' ? $areaOtro : self::SIN_DATO;
    }

    /**
     * Devuelve la fecha de inicio de la pasantía en formato ISO Y-m-d desde pasantes.fecha_inicio_pasantia.
     */
    public function calcularFechaInicio(Pasante $pasante): ?string
    {
        return $pasante->fecha_inicio_pasantia?->format('Y-m-d');
    }

    /**
     * Formatea condición académica y carrera con texto neutro (Decisión 6).
     *
     * @return array{condicion: ?string, carrera: string, subtitulo: string}
     */
    public function formatearCondicionYCarrera(?Estudiante $estudiante, ?string $carreraFallback = null): array
    {
        $carrera = trim((string) ($estudiante?->carrera ?? $carreraFallback ?? ''));
        $condicion = $estudiante?->condicion;
        if ($condicion !== null) {
            $condicion = strtolower(trim($condicion)) ?: null;
        }

        if ($carrera === '') {
            return [
                'condicion' => $condicion,
                'carrera' => self::SIN_DATO,
                'subtitulo' => self::SIN_DATO,
            ];
        }

        $subtitulo = match ($condicion) {
            'egresado' => "Egresado(a) de {$carrera}",
            'estudiante' => "Estudiante de {$carrera}",
            default => $carrera,
        };

        return [
            'condicion' => $condicion,
            'carrera' => $carrera,
            'subtitulo' => $subtitulo,
        ];
    }

    /**
     * Resuelve la URL versionada de foto para el pasante sin exponer data:image/base64 en JSON.
     */
    public function resolverFotoVersionadaUrl(
        Pasante $pasante,
        ?FotoPerfil $fotoPerfil,
        ?CurriculumVitae $cv
    ): ?string {
        if ($fotoPerfil !== null) {
            return '/api/supervision/estudiantes/'.$pasante->id.'/foto?v='.$fotoPerfil->version();
        }

        $cvFoto = trim((string) ($cv?->foto_url ?? ''));
        if ($cvFoto !== '') {
            $version = substr(hash('sha256', $cvFoto.'|'.($cv?->updated_at?->timestamp ?? 0)), 0, 12);

            return '/api/supervision/estudiantes/'.$pasante->id.'/foto?v='.$version;
        }

        return null;
    }

    /**
     * Encargado en la empresa (persona de la empresa que tiene al pasante a su cargo).
     * Devuelve null cuando no se ha registrado: nunca se sustituye por el supervisor.
     */
    public function calcularEncargadoEmpresa(Pasante $pasante): ?string
    {
        $encargado = trim((string) ($pasante->encargado_nombre ?? ''));

        return $encargado !== '' ? $encargado : null;
    }

    /**
     * Formatea una fila de la tabla de Estudiantes Asignados exponiendo solo los campos permitidos.
     *
     * @return array<string, mixed>
     */
    public function formatearItemLista(Pasante $pasante, bool $incluirSupervisor): array
    {
        $user = $pasante->user;
        $estudiante = $pasante->estudiante;
        $nombre = trim(
            ($user?->nombres ?? $estudiante?->nombres ?? '')
            .' '
            .($user?->apellidos ?? $estudiante?->apellidos ?? '')
        );
        if ($nombre === '') {
            $nombre = self::SIN_DATO;
        }

        $correo = trim((string) ($user?->correo_institucional ?? $estudiante?->correo_secundario ?? ''));
        if ($correo === '') {
            $correo = self::SIN_DATO;
        }

        $empresa = trim((string) ($pasante->empresa?->nombre ?? ''));
        if ($empresa === '') {
            $empresa = self::SIN_DATO;
        }

        $sup = $pasante->asignacionActiva?->supervisor;
        $nombreSup = trim(($sup?->nombres ?? '').' '.($sup?->apellidos ?? ''));

        $item = [
            'pasante_id' => (int) $pasante->id,
            'nombre' => $nombre,
            'correo' => $correo,
            'area' => $this->calcularArea($pasante),
            'empresa' => $empresa,
            'encargado' => $this->calcularEncargadoEmpresa($pasante),
            'fecha_inicio' => $this->calcularFechaInicio($pasante),
            'fase' => $this->calcularFase(
                $pasante,
                (bool) $pasante->getAttribute('tiene_informe_pendiente'),
                (bool) $pasante->getAttribute('tiene_reporte_enviado')
            ),
            'foto_url' => $this->resolverFotoVersionadaUrl(
                $pasante,
                $user?->fotoPerfil,
                $pasante->curriculumVitae
            ),
        ];

        if ($incluirSupervisor) {
            $item['supervisor'] = $nombreSup !== '' ? $nombreSup : self::SIN_DATO;
        }

        return $item;
    }

    /**
     * Formatea el expediente completo del pasante para FASE 3 (sin base64, sin PII extra
     * y con historial construido exclusivamente desde reportes e informes_finales).
     *
     * @return array<string, mixed>
     */
    public function formatearExpedienteCompleto(
        Pasante $pasante,
        Collection $portafolios
    ): array {
        $user = $pasante->user;
        $est = $pasante->estudiante;
        $cv = $pasante->curriculumVitae;
        $sup = $pasante->asignacionActiva?->supervisor;

        $nombre = trim(
            ($user?->nombres ?? $est?->nombres ?? '')
            .' '
            .($user?->apellidos ?? $est?->apellidos ?? '')
        );
        if ($nombre === '') {
            $nombre = self::SIN_DATO;
        }

        $correo = trim((string) ($user?->correo_institucional ?? $est?->correo_secundario ?? $cv?->email ?? ''));
        $direccion = trim((string) ($cv?->direccion ?? $est?->direccion ?? ''));
        $telefono = trim((string) ($cv?->telefono ?? $est?->celular ?? $est?->telefono ?? ''));

        $empresa = trim((string) ($pasante->empresa?->nombre ?? ''));
        $nombreSup = trim(($sup?->nombres ?? '').' '.($sup?->apellidos ?? ''));

        $condicionYCarrera = $this->formatearCondicionYCarrera($est, $pasante->area);

        $tieneInformePendiente = $pasante->informesFinales->contains(function (InformeFinal $inf): bool {
            return in_array(mb_strtolower(trim((string) $inf->estado), 'UTF-8'), self::ESTADOS_INFORME_EN_REVISION, true);
        });
        $tieneReporteEnviado = $pasante->reportes->contains(function (Reporte $rep): bool {
            $estado = mb_strtolower(trim((string) $rep->estado), 'UTF-8');

            return $estado !== '' && $estado !== 'borrador';
        });

        $fase = $this->calcularFase($pasante, $tieneInformePendiente, $tieneReporteEnviado);
        $finalizado = mb_strtolower(trim((string) $pasante->estado), 'UTF-8') === 'completada';

        return [
            'pasante_id' => (int) $pasante->id,
            'user_id' => (int) $pasante->user_id,
            'nombre' => $nombre,
            'carrera' => $condicionYCarrera['carrera'],
            'condicion' => $condicionYCarrera['condicion'],
            'subtitulo' => $condicionYCarrera['subtitulo'],
            'supervisor' => $nombreSup !== '' ? $nombreSup : self::SIN_DATO,
            'encargado' => $this->calcularEncargadoEmpresa($pasante),
            'empresa' => $empresa !== '' ? $empresa : self::SIN_DATO,
            'area' => $this->calcularArea($pasante),
            'fecha_inicio' => $this->calcularFechaInicio($pasante),
            'fase' => $fase,
            'estado' => $finalizado ? 'completada' : 'en_proceso',
            'finalizado' => $finalizado,
            'foto_url' => $this->resolverFotoVersionadaUrl($pasante, $user?->fotoPerfil, $cv),
            'tiene_cv' => $cv !== null,
            'cv_id' => $cv?->id,
            'contacto' => [
                'direccion' => $direccion !== '' ? $direccion : self::SIN_DATO,
                'email' => $correo !== '' ? $correo : self::SIN_DATO,
                'telefono' => $telefono !== '' ? $telefono : self::SIN_DATO,
            ],
            'cv' => $cv ? [
                'id' => (int) $cv->id,
                'titulo_cv' => $cv->titulo_cv,
                'profesion' => $cv->profesion,
                'sobre_mi' => trim((string) ($cv->sobre_mi ?? '')) ?: self::SIN_DATO,
                'educacion' => $this->normalizarListaCv($cv->educacion),
                'idiomas' => $this->normalizarListaCv($cv->idiomas),
                'conocimientos' => $this->normalizarListaCv($cv->conocimientos),
                'valores' => $this->normalizarListaCv($cv->valores),
                'certificados' => $this->normalizarListaCv($cv->certificados),
                'logros' => $this->normalizarListaCv($cv->logros),
                'estado' => $cv->estado,
                'updated_at' => optional($cv->updated_at)->toISOString(),
            ] : null,
            'portafolio' => $this->formatearPortafolio($portafolios),
            'historial_progreso' => $this->construirHistorialDesdeEntregables($pasante),
        ];
    }

    /**
     * Normaliza listas del CV sin perder entradas ni devolver vacíos.
     *
     * @return list<mixed>
     */
    private function normalizarListaCv(mixed $valor): array
    {
        if (is_string($valor)) {
            $trim = trim($valor);
            if ($trim === '') {
                return [];
            }
            $decodificado = json_decode($trim, true);
            $valor = is_array($decodificado) ? $decodificado : preg_split('/\r?\n/', $trim);
        }

        if (! is_array($valor)) {
            return [];
        }

        $resultado = [];
        foreach ($valor as $item) {
            if (is_string($item)) {
                $limpio = trim($item);
                if ($limpio !== '') {
                    $resultado[] = $limpio;
                }
            } elseif (is_array($item) && ! empty(array_filter($item, static fn ($v) => trim((string) $v) !== ''))) {
                $resultado[] = $item;
            }
        }

        return $resultado;
    }

    /**
     * Sanitiza enlaces de portafolio bloqueando esquemas inseguros (javascript:, vbscript:, data:, //)
     * y los clasifica en GitHub, LinkedIn y Web.
     *
     * @return array{github: ?string, linkedin: ?string, web: ?string, enlaces: list<array{id: int, tipo: string, titulo: string, url: string}>}
     */
    public function formatearPortafolio(Collection $portafolios): array
    {
        $github = null;
        $linkedin = null;
        $web = null;
        $enlaces = [];

        foreach ($portafolios as $item) {
            /** @var Portafolio $item */
            $urlSegura = $this->sanitizarUrlExterna($item->link_portafolio);
            if ($urlSegura === null) {
                continue;
            }

            $titulo = trim((string) ($item->titulo ?? ''));
            $host = strtolower((string) parse_url($urlSegura, PHP_URL_HOST));
            $tituloLower = mb_strtolower($titulo, 'UTF-8');

            if (str_contains($host, 'github.com') || str_contains($tituloLower, 'github')) {
                $tipo = 'github';
                $github ??= $urlSegura;
            } elseif (str_contains($host, 'linkedin.com') || str_contains($tituloLower, 'linkedin')) {
                $tipo = 'linkedin';
                $linkedin ??= $urlSegura;
            } else {
                $tipo = 'web';
                $web ??= $urlSegura;
            }

            $enlaces[] = [
                'id' => (int) $item->id,
                'tipo' => $tipo,
                'titulo' => $titulo !== '' ? $titulo : ucfirst($tipo),
                'url' => $urlSegura,
            ];
        }

        return [
            'github' => $github,
            'linkedin' => $linkedin,
            'web' => $web,
            'enlaces' => $enlaces,
        ];
    }

    /**
     * Permite únicamente URLs http/https válidas para enlaces externos del portafolio.
     */
    public function sanitizarUrlExterna(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        $trimmed = trim($raw);
        if ($trimmed === '' || preg_match('/[\x00-\x1F\x7F]/', $trimmed)) {
            return null;
        }

        if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '/') || str_starts_with($trimmed, '\\')) {
            return null;
        }

        if (! preg_match('/^[a-z][a-z0-9+.-]*:/i', $trimmed)) {
            $trimmed = 'https://'.$trimmed;
        }

        $esquema = strtolower((string) parse_url($trimmed, PHP_URL_SCHEME));
        $host = (string) parse_url($trimmed, PHP_URL_HOST);

        if (! in_array($esquema, ['http', 'https'], true) || $host === '') {
            return null;
        }

        return filter_var($trimmed, FILTER_VALIDATE_URL) !== false ? $trimmed : null;
    }

    /**
     * Construye el historial de progreso directamente desde los reportes e informes finales
     * del pasante (sin leer la tabla historial_progreso), conservando el estado real de cada uno
     * y agrupado por fecha descendente.
     *
     * @return list<array{fecha: string, eventos: list<array<string, mixed>>}>
     */
    private function construirHistorialDesdeEntregables(Pasante $pasante): array
    {
        $tz = config('app.timezone', 'America/El_Salvador');
        $crudos = [];

        foreach ($pasante->reportes as $rep) {
            /** @var Reporte $rep */
            $estado = trim((string) $rep->estado);
            if ($estado === '' || mb_strtolower($estado, 'UTF-8') === 'borrador') {
                continue;
            }

            $fecha = $rep->created_at ? Carbon::parse($rep->created_at)->setTimezone($tz) : null;
            $mesTexto = trim((string) $rep->mes);
            $titulo = $mesTexto !== '' ? "Envío de reporte de {$mesTexto}" : 'Envío de reporte';

            $crudos[] = [
                'orden_ts' => $fecha?->timestamp ?? 0,
                'tipo' => 'reporte',
                'registro_id' => (int) $rep->id,
                'titulo' => $titulo,
                'estado' => $estado,
                'fecha' => $fecha,
            ];
        }

        foreach ($pasante->informesFinales as $inf) {
            /** @var InformeFinal $inf */
            $estado = trim((string) $inf->estado);
            if ($estado === '' || mb_strtolower($estado, 'UTF-8') === 'borrador') {
                continue;
            }

            $fecha = $inf->created_at ? Carbon::parse($inf->created_at)->setTimezone($tz) : null;

            $crudos[] = [
                'orden_ts' => $fecha?->timestamp ?? 0,
                'tipo' => 'informe_final',
                'registro_id' => (int) $inf->id,
                'titulo' => 'Envío de informe final',
                'estado' => $estado,
                'fecha' => $fecha,
            ];
        }

        // Calcular progreso acumulado en orden cronológico ascendente (10% por reporte hasta 70%, 100% informe final)
        usort($crudos, static function (array $a, array $b): int {
            if ($a['orden_ts'] !== $b['orden_ts']) {
                return $a['orden_ts'] <=> $b['orden_ts'];
            }
            if ($a['tipo'] !== $b['tipo']) {
                return $a['tipo'] === 'reporte' ? -1 : 1;
            }

            return $a['registro_id'] <=> $b['registro_id'];
        });

        $reportesAcumulados = 0;
        foreach ($crudos as &$item) {
            if ($item['tipo'] === 'informe_final') {
                $item['progreso'] = 100;
            } else {
                $reportesAcumulados++;
                $item['progreso'] = min(70, $reportesAcumulados * 10);
            }
        }
        unset($item);

        // Ordenar descendente para visualización
        $crudos = array_reverse($crudos);
        $grupos = [];

        foreach ($crudos as $evento) {
            /** @var ?Carbon $fecha */
            $fecha = $evento['fecha'];
            $fechaGrupo = $fecha ? $fecha->copy()->locale('es')->isoFormat('DD [de] MMMM [de] YYYY') : self::SIN_DATO;
            $fechaHora = $fecha ? $fecha->copy()->locale('es')->isoFormat('DD [de] MMM. - hh:mm:ss a') : self::SIN_DATO;

            if (! isset($grupos[$fechaGrupo])) {
                $grupos[$fechaGrupo] = [
                    'fecha' => $fechaGrupo,
                    'eventos' => [],
                ];
            }

            $grupos[$fechaGrupo]['eventos'][] = [
                'id' => $evento['tipo'].'-'.$evento['registro_id'],
                'tipo' => $evento['tipo'],
                'registro_id' => $evento['registro_id'],
                'titulo' => $evento['titulo'],
                'fecha_hora' => $fechaHora,
                'fecha_iso' => $fecha?->toISOString(),
                'progreso' => $evento['progreso'],
                'estado' => $evento['estado'],
            ];
        }

        return array_values($grupos);
    }

    /**
     * Calcula una huella ETag ligera (1 sola consulta escalar) para GET /api/supervision/resumen,
     * evitando ejecutar las consultas agregadas y de perfil cuando no hay cambios.
     */
    public function calcularEtagResumen(int $authUserId, bool $esVicedecano): string
    {
        if ($esVicedecano) {
            $fila = DB::selectOne("
                SELECT
                    (SELECT u.updated_at FROM users u WHERE u.id = ?) AS u_upd,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(pa.updated_at) AS VARCHAR(64)), '') FROM personal_administrativo pa WHERE pa.user_id = ?) AS pa_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(fp.updated_at) AS VARCHAR(64)), '') || '|' || COALESCE(MAX(fp.hash), '') FROM fotos_perfil fp WHERE fp.user_id = ?) AS fp_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(p.updated_at) AS VARCHAR(64)), '') || '|' || CAST(COALESCE(SUM(CASE WHEN LOWER(TRIM(COALESCE(p.estado, ''))) = 'completada' THEN 1 ELSE 0 END), 0) AS VARCHAR(20)) FROM pasantes p) AS p_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(r.updated_at) AS VARCHAR(64)), '') FROM reportes r) AS r_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(i.updated_at) AS VARCHAR(64)), '') FROM informes_finales i) AS i_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || CAST(COALESCE(MAX(a.id), 0) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(a.updated_at) AS VARCHAR(64)), '') FROM asignaciones_supervision a WHERE a.estado = 'activa') AS a_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(updated_at) AS VARCHAR(64)), '') FROM personal_administrativo WHERE rol = 'supervisor' AND estado = 'activo') AS sup_stat
            ", [$authUserId, $authUserId, $authUserId]);

            return $this->hashearEstado([
                'v' => 3,
                'ruta' => 'resumen',
                'uid' => $authUserId,
                'rol' => 'vice_decano',
                'fila' => (array) $fila,
            ]);
        }

        $fila = DB::selectOne("
            WITH mis_pasantes AS (
                SELECT
                    a.id AS asig_id,
                    a.pasante_id,
                    a.updated_at AS asig_upd,
                    p.estado AS p_estado,
                    p.updated_at AS p_upd
                FROM asignaciones_supervision a
                INNER JOIN pasantes p ON p.id = a.pasante_id
                WHERE a.supervisor_id = ?
                  AND a.estado = 'activa'
            )
            SELECT
                (SELECT u.updated_at FROM users u WHERE u.id = ?) AS u_upd,
                (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(pa.updated_at) AS VARCHAR(64)), '') FROM personal_administrativo pa WHERE pa.user_id = ?) AS pa_stat,
                (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(fp.updated_at) AS VARCHAR(64)), '') || '|' || COALESCE(MAX(fp.hash), '') FROM fotos_perfil fp WHERE fp.user_id = ?) AS fp_stat,
                (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || CAST(COALESCE(SUM(pasante_id), 0) AS VARCHAR(20)) || '|' || CAST(COALESCE(MAX(asig_id), 0) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(asig_upd) AS VARCHAR(64)), '') FROM mis_pasantes) AS a_stat,
                (SELECT COALESCE(CAST(MAX(p_upd) AS VARCHAR(64)), '') || '|' || CAST(COALESCE(SUM(CASE WHEN LOWER(TRIM(COALESCE(p_estado, ''))) = 'completada' THEN 1 ELSE 0 END), 0) AS VARCHAR(20)) FROM mis_pasantes) AS p_stat,
                (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(r.updated_at) AS VARCHAR(64)), '') FROM reportes r INNER JOIN mis_pasantes m ON m.pasante_id = r.pasante_id) AS r_stat,
                (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(i.updated_at) AS VARCHAR(64)), '') FROM informes_finales i INNER JOIN mis_pasantes m ON m.pasante_id = i.pasante_id) AS i_stat
        ", [$authUserId, $authUserId, $authUserId, $authUserId]);

        return $this->hashearEstado([
            'v' => 4,
            'ruta' => 'resumen',
            'uid' => $authUserId,
            'rol' => 'supervisor',
            'fila' => (array) $fila,
        ]);
    }

    /**
     * Calcula una huella ETag ligera (1 sola consulta escalar) para GET /api/supervision/estudiantes,
     * evitando ejecutar la paginación SQL con EXISTS y carga de relaciones si nada cambió.
     *
     * @param  array<string, mixed>  $filtros
     */
    public function calcularEtagListaEstudiantes(int $authUserId, bool $esVicedecano, array $filtros): string
    {
        if ($esVicedecano) {
            $fila = DB::selectOne("
                SELECT
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || CAST(COALESCE(SUM(a.pasante_id), 0) AS VARCHAR(20)) || '|' || CAST(COALESCE(MAX(a.id), 0) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(a.updated_at) AS VARCHAR(64)), '') FROM asignaciones_supervision a WHERE a.estado = 'activa') AS a_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(p.updated_at) AS VARCHAR(64)), '') FROM pasantes p) AS p_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(r.updated_at) AS VARCHAR(64)), '') FROM reportes r) AS r_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(i.updated_at) AS VARCHAR(64)), '') FROM informes_finales i) AS i_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(u.updated_at) AS VARCHAR(64)), '') FROM users u) AS u_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(fp.updated_at) AS VARCHAR(64)), '') || '|' || COALESCE(MAX(fp.hash), '') FROM fotos_perfil fp) AS fp_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(cv.updated_at) AS VARCHAR(64)), '') FROM curriculum_vitae cv) AS cv_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(emp.updated_at) AS VARCHAR(64)), '') FROM empresas emp) AS emp_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(ap.updated_at) AS VARCHAR(64)), '') FROM areas_pasantia ap) AS ap_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(e.updated_at) AS VARCHAR(64)), '') FROM estudiantes e) AS est_stat
            ");
        } else {
            $fila = DB::selectOne("
                WITH mis_pasantes AS (
                    SELECT
                        a.id AS asig_id,
                        a.pasante_id,
                        a.updated_at AS asig_upd,
                        p.user_id,
                        p.estudiante_id,
                        p.empresa_id,
                        p.updated_at AS p_upd
                    FROM asignaciones_supervision a
                    INNER JOIN pasantes p ON p.id = a.pasante_id
                    WHERE a.supervisor_id = ?
                      AND a.estado = 'activa'
                )
                SELECT
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || CAST(COALESCE(SUM(pasante_id), 0) AS VARCHAR(20)) || '|' || CAST(COALESCE(MAX(asig_id), 0) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(asig_upd) AS VARCHAR(64)), '') FROM mis_pasantes) AS a_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(p_upd) AS VARCHAR(64)), '') FROM mis_pasantes) AS p_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(r.updated_at) AS VARCHAR(64)), '') FROM reportes r INNER JOIN mis_pasantes m ON m.pasante_id = r.pasante_id) AS r_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(i.updated_at) AS VARCHAR(64)), '') FROM informes_finales i INNER JOIN mis_pasantes m ON m.pasante_id = i.pasante_id) AS i_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(u.updated_at) AS VARCHAR(64)), '') FROM users u INNER JOIN mis_pasantes m ON m.user_id = u.id) AS u_stat,
                    (SELECT u.updated_at FROM users u WHERE u.id = ?) AS sup_upd,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(fp.updated_at) AS VARCHAR(64)), '') || '|' || COALESCE(MAX(fp.hash), '') FROM fotos_perfil fp INNER JOIN mis_pasantes m ON m.user_id = fp.user_id) AS fp_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(cv.updated_at) AS VARCHAR(64)), '') FROM curriculum_vitae cv INNER JOIN mis_pasantes m ON m.user_id = cv.usuario_id) AS cv_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(emp.updated_at) AS VARCHAR(64)), '') FROM empresas emp INNER JOIN mis_pasantes m ON m.empresa_id = emp.id) AS emp_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(ap.updated_at) AS VARCHAR(64)), '') FROM areas_pasantia ap) AS ap_stat,
                    (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(e.updated_at) AS VARCHAR(64)), '') FROM estudiantes e INNER JOIN mis_pasantes m ON m.estudiante_id = e.id) AS est_stat
            ", [$authUserId, $authUserId]);
        }

        return $this->hashearEstado([
            'v' => 4,
            'ruta' => 'estudiantes',
            'rol' => $esVicedecano ? 'vice_decano' : 'supervisor',
            'uid' => $esVicedecano ? 0 : $authUserId,
            'query' => $filtros,
            'fila' => (array) $fila,
        ]);
    }

    /**
     * Verifica existencia y asignación activa del pasante mediante una lectura mínima
     * antes de cargar las relaciones pesadas del expediente completo.
     */
    public function obtenerAccesoExpedienteLigero(int $pasanteId): ?object
    {
        return DB::selectOne("
            SELECT
                p.id,
                p.user_id,
                p.estudiante_id,
                p.empresa_id,
                p.area_id,
                a.id AS asig_id,
                a.supervisor_id AS asig_supervisor_id
            FROM pasantes p
            LEFT JOIN asignaciones_supervision a
                ON a.pasante_id = p.id
               AND a.estado = 'activa'
            WHERE p.id = ?
            ORDER BY a.id DESC
            LIMIT 1
        ", [$pasanteId]);
    }

    /**
     * Calcula una huella ETag ligera (1 consulta escalar por pasante) para GET /api/supervision/estudiantes/{id},
     * evitando cargar CV, portafolios, reportes e informes finales si no hay cambios.
     */
    public function calcularEtagExpediente(object $accesoLigero): string
    {
        $pasanteId = (int) $accesoLigero->id;
        $userId = (int) ($accesoLigero->user_id ?? 0);
        $estudianteId = (int) ($accesoLigero->estudiante_id ?? 0);
        $empresaId = (int) ($accesoLigero->empresa_id ?? 0);
        $areaId = (int) ($accesoLigero->area_id ?? 0);
        $supervisorId = (int) ($accesoLigero->asig_supervisor_id ?? 0);

        $fila = DB::selectOne("
            SELECT
                (SELECT p.updated_at FROM pasantes p WHERE p.id = ?) AS p_upd,
                (SELECT COUNT(*) FROM asignaciones_supervision a WHERE a.pasante_id = ? AND a.estado = 'activa') AS a_cnt,
                (SELECT MAX(a.id) FROM asignaciones_supervision a WHERE a.pasante_id = ? AND a.estado = 'activa') AS a_id,
                (SELECT MAX(a.updated_at) FROM asignaciones_supervision a WHERE a.pasante_id = ? AND a.estado = 'activa') AS a_upd,
                (SELECT COUNT(*) FROM users u WHERE u.id = ?) AS u_cnt,
                (SELECT u.updated_at FROM users u WHERE u.id = ?) AS u_upd,
                (SELECT COUNT(*) FROM users s WHERE s.id = ?) AS sup_cnt,
                (SELECT s.updated_at FROM users s WHERE s.id = ?) AS sup_upd,
                (SELECT COUNT(*) FROM estudiantes e WHERE e.id = ?) AS est_cnt,
                (SELECT e.updated_at FROM estudiantes e WHERE e.id = ?) AS est_upd,
                (SELECT COUNT(*) FROM empresas emp WHERE emp.id = ?) AS emp_cnt,
                (SELECT emp.updated_at FROM empresas emp WHERE emp.id = ?) AS emp_upd,
                (SELECT COUNT(*) FROM areas_pasantia ap WHERE ap.id = ?) AS ap_cnt,
                (SELECT ap.updated_at FROM areas_pasantia ap WHERE ap.id = ?) AS ap_upd,
                (SELECT COUNT(*) FROM fotos_perfil fp WHERE fp.user_id = ?) AS fp_cnt,
                (SELECT MAX(fp.updated_at) FROM fotos_perfil fp WHERE fp.user_id = ?) AS fp_upd,
                (SELECT MAX(fp.hash) FROM fotos_perfil fp WHERE fp.user_id = ?) AS fp_hash,
                (SELECT COUNT(*) FROM curriculum_vitae cv WHERE cv.usuario_id = ?) AS cv_cnt,
                (SELECT MAX(cv.updated_at) FROM curriculum_vitae cv WHERE cv.usuario_id = ?) AS cv_upd,
                (SELECT COUNT(*) FROM portafolios pt WHERE pt.usuario_id = ?) AS pt_cnt,
                (SELECT MAX(pt.updated_at) FROM portafolios pt WHERE pt.usuario_id = ?) AS pt_upd,
                (SELECT COUNT(*) FROM reportes r WHERE r.pasante_id = ?) AS r_cnt,
                (SELECT MAX(r.updated_at) FROM reportes r WHERE r.pasante_id = ?) AS r_upd,
                (SELECT COUNT(*) FROM informes_finales i WHERE i.pasante_id = ?) AS i_cnt,
                (SELECT MAX(i.updated_at) FROM informes_finales i WHERE i.pasante_id = ?) AS i_upd
        ", [
            $pasanteId,
            $pasanteId, $pasanteId, $pasanteId,
            $userId, $userId,
            $supervisorId, $supervisorId,
            $estudianteId, $estudianteId,
            $empresaId, $empresaId,
            $areaId, $areaId,
            $userId, $userId, $userId,
            $userId, $userId,
            $userId, $userId,
            $pasanteId, $pasanteId,
            $pasanteId, $pasanteId,
        ]);

        return $this->hashearEstado([
            'v' => 2,
            'ruta' => 'expediente',
            'pasante_id' => $pasanteId,
            'supervisor_id' => $supervisorId,
            'fila' => (array) $fila,
        ]);
    }

    /**
     * Calcula una huella ETag ligera (1 consulta escalar) para GET /api/supervision/pasantes-asignacion.
     *
     * @param  array<string, mixed>  $filtros
     */
    public function calcularEtagPasantesAsignacion(array $filtros): string
    {
        $fila = DB::selectOne("
            SELECT
                (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(updated_at) AS VARCHAR(64)), '') FROM users WHERE LOWER(TRIM(COALESCE(rol, ''))) IN ('estudiante', 'pasante') AND LOWER(TRIM(COALESCE(estado, ''))) = 'activo') AS u_stat,
                (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(updated_at) AS VARCHAR(64)), '') FROM pasantes) AS p_stat,
                (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || CAST(COALESCE(SUM(pasante_id), 0) AS VARCHAR(20)) || '|' || CAST(COALESCE(MAX(id), 0) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(updated_at) AS VARCHAR(64)), '') FROM asignaciones_supervision WHERE estado = 'activa') AS a_stat,
                (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(updated_at) AS VARCHAR(64)), '') FROM users WHERE rol = 'supervisor') AS sup_stat,
                (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(updated_at) AS VARCHAR(64)), '') FROM empresas) AS emp_stat,
                (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(updated_at) AS VARCHAR(64)), '') FROM areas_pasantia) AS ap_stat,
                (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(updated_at) AS VARCHAR(64)), '') FROM estudiantes) AS est_stat,
                (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(updated_at) AS VARCHAR(64)), '') || '|' || COALESCE(MAX(hash), '') FROM fotos_perfil) AS fp_stat,
                (SELECT CAST(COUNT(*) AS VARCHAR(20)) || '|' || COALESCE(CAST(MAX(updated_at) AS VARCHAR(64)), '') FROM curriculum_vitae) AS cv_stat
        ");

        return $this->hashearEstado([
            'v' => 3,
            'ruta' => 'pasantes_asignacion',
            'query' => $filtros,
            'fila' => (array) $fila,
        ]);
    }

    /**
     * Serializa y hashea en SHA-256 una estructura de estado ligero para ETag.
     *
     * @param  array<string, mixed>  $estado
     */
    private function hashearEstado(array $estado): string
    {
        return hash('sha256', (string) json_encode($estado, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
