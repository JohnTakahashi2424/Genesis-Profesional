<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Models\Pasante;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class EmpresasProponerCommand extends Command
{
    protected $signature = 'empresas:proponer
        {--aplicar : Crea empresas propuestas no dudosas y vincula pasantes sin empresa asignada}
        {--confirmar=* : Número(s) de grupo dudoso a confirmar explícitamente (requiere --nombre y --aplicar)}
        {--nombre= : Nombre final elegido para el grupo confirmado explícitamente}';

    protected $description = 'Analiza informes_finales.institucion en modo solo lectura para proponer empresas agrupadas; los grupos con variantes distintas requieren confirmación explícita.';

    /**
     * Palabras genéricas ignoradas al agrupar nombres parecidos.
     *
     * @var list<string>
     */
    private const PALABRAS_GENERICAS = [
        'empresa',
        'empresas',
        'compania',
        'cia',
        'institucion',
        'sociedad',
        'sa',
        'de',
        'cv',
        's',
        'a',
        'c',
        'v',
        'ltda',
    ];

    public function handle(): int
    {
        $aplicar = (bool) $this->option('aplicar');
        $confirmadosRaw = array_values(array_filter(
            array_map(static fn ($v): int => (int) $v, (array) $this->option('confirmar')),
            static fn (int $n): bool => $n > 0
        ));
        $nombreElegido = trim((string) preg_replace('/\s+/', ' ', (string) $this->option('nombre')));

        if (! empty($confirmadosRaw) && $nombreElegido === '') {
            $this->error('Debes indicar --nombre="Nombre Final" cuando usas --confirmar=<n>.');

            return self::FAILURE;
        }

        if (count($confirmadosRaw) > 1 && $nombreElegido !== '') {
            $this->error('Cuando confirmes con --nombre, indica un solo grupo por ejecución (--confirmar=<n>).');

            return self::FAILURE;
        }

        $informes = DB::table('informes_finales')
            ->select(['id', 'user_id', 'pasante_id', 'institucion'])
            ->orderBy('id')
            ->get();

        $pasantePorUserId = Pasante::query()
            ->pluck('id', 'user_id')
            ->all();

        $grupos = [];
        $clavesPorPasante = [];

        foreach ($informes as $inf) {
            $raw = trim((string) preg_replace('/\s+/', ' ', (string) ($inf->institucion ?? '')));
            if ($raw === '') {
                continue;
            }

            $pasanteId = $inf->pasante_id ? (int) $inf->pasante_id : (int) ($pasantePorUserId[$inf->user_id] ?? 0);
            $clave = $this->claveAgrupacion($raw);

            if (! isset($grupos[$clave])) {
                $grupos[$clave] = [
                    'clave' => $clave,
                    'variantes' => [],
                    'pasante_ids' => [],
                    'informe_ids' => [],
                ];
            }

            $grupos[$clave]['variantes'][$raw] = true;
            $grupos[$clave]['informe_ids'][] = (int) $inf->id;
            if ($pasanteId > 0) {
                $grupos[$clave]['pasante_ids'][$pasanteId] = true;
                $clavesPorPasante[$pasanteId][$clave] = true;
            }
        }

        if (empty($grupos)) {
            $this->info('No se encontraron instituciones en informes_finales.');

            return self::SUCCESS;
        }

        ksort($grupos);
        $claves = array_keys($grupos);
        $paresDudosos = [];
        $clavesSimilaresDudosas = [];

        $totalClaves = count($claves);
        for ($i = 0; $i < $totalClaves; $i++) {
            for ($j = $i + 1; $j < $totalClaves; $j++) {
                $a = $claves[$i];
                $b = $claves[$j];
                if ($this->sonClavesSimilaresDudosas($a, $b)) {
                    $paresDudosos[] = [$a, $b];
                    $clavesSimilaresDudosas[$a] = true;
                    $clavesSimilaresDudosas[$b] = true;
                }
            }
        }

        $pasantesConflictivos = [];
        foreach ($clavesPorPasante as $pid => $setClaves) {
            if (count($setClaves) > 1) {
                $pasantesConflictivos[$pid] = array_keys($setClaves);
            }
        }

        $this->info('=== PROPUESTA DE EMPRESAS DESDE informes_finales.institucion ===');

        $propuestasAplicables = [];
        $numero = 0;
        foreach ($grupos as $clave => $g) {
            $numero++;
            $variantes = array_keys($g['variantes']);
            $tieneVariantesDistintas = count($variantes) > 1;
            $esDudosaPorSimilitud = isset($clavesSimilaresDudosas[$clave]);
            $esDudosa = $tieneVariantesDistintas || $esDudosaPorSimilitud;
            $confirmadoExplicitamente = in_array($numero, $confirmadosRaw, true);

            $nombreFinal = $confirmadoExplicitamente && $nombreElegido !== ''
                ? $nombreElegido
                : $this->elegirNombreCanonico($variantes);
            $nombreNorm = Empresa::normalizarNombre($nombreFinal);
            $pasanteIds = array_keys($g['pasante_ids']);

            $motivo = [];
            if ($tieneVariantesDistintas) {
                $motivo[] = 'nombres escritos distinto';
            }
            if ($esDudosaPorSimilitud) {
                $motivo[] = 'similitud con otro grupo';
            }

            if ($esDudosa && ! $confirmadoExplicitamente) {
                $etiqueta = "[DUDOSO - requiere --confirmar={$numero} --nombre=\"...\"]";
            } elseif ($confirmadoExplicitamente) {
                $etiqueta = '[CONFIRMADO]';
            } else {
                $etiqueta = '[PROPUESTA]';
            }

            $detalleMotivo = empty($motivo) ? '' : ' ('.implode(', ', $motivo).')';
            $this->line(sprintf(
                '#%d %s "%s" (normalizado: "%s") <= [%s] | pasante_ids: [%s]%s',
                $numero,
                $etiqueta,
                $nombreFinal,
                $nombreNorm,
                implode(', ', array_map(static fn (string $v): string => "\"{$v}\"", $variantes)),
                implode(', ', $pasanteIds),
                $detalleMotivo
            ));

            if (! $esDudosa || $confirmadoExplicitamente) {
                $propuestasAplicables[$numero] = [
                    'nombre' => mb_substr($nombreFinal, 0, 150, 'UTF-8'),
                    'nombre_normalizado' => mb_substr($nombreNorm, 0, 150, 'UTF-8'),
                    'pasante_ids' => $pasanteIds,
                    'confirmado' => $confirmadoExplicitamente,
                ];
            }
        }

        foreach ($paresDudosos as [$a, $b]) {
            $this->warn("[DUDOSO] Nombres parecidos que requieren revisión manual: '{$a}' vs '{$b}'.");
        }

        foreach ($pasantesConflictivos as $pid => $lista) {
            $this->warn("[CONFLICTO] El pasante #{$pid} tiene informes con empresas distintas (".implode(' / ', $lista).'); se omite su asignación automática.');
        }

        if (! $aplicar) {
            $this->line('Modo solo lectura: no se modificó la base de datos. Usa --aplicar para guardar propuestas no dudosas, o --aplicar --confirmar=<n> --nombre="Nombre" para grupos dudosos.');

            return self::SUCCESS;
        }

        foreach ($confirmadosRaw as $nConfirmado) {
            if (! isset($propuestasAplicables[$nConfirmado])) {
                $this->error("No existe el grupo #{$nConfirmado} entre las propuestas.");

                return self::FAILURE;
            }
        }

        $empresasCreadas = 0;
        $pasantesVinculados = 0;

        DB::transaction(function () use ($propuestasAplicables, $pasantesConflictivos, &$empresasCreadas, &$pasantesVinculados): void {
            foreach ($propuestasAplicables as $prop) {
                $empresa = Empresa::firstOrCreate(
                    ['nombre_normalizado' => $prop['nombre_normalizado']],
                    ['nombre' => $prop['nombre']]
                );

                if ($empresa->wasRecentlyCreated) {
                    $empresasCreadas++;
                }

                $idsElegibles = array_values(array_filter(
                    $prop['pasante_ids'],
                    static fn (int $pid): bool => $prop['confirmado'] || ! isset($pasantesConflictivos[$pid])
                ));

                if (! empty($idsElegibles)) {
                    $actualizados = Pasante::whereIn('id', $idsElegibles)
                        ->whereNull('empresa_id')
                        ->update(['empresa_id' => $empresa->id]);
                    $pasantesVinculados += $actualizados;
                }
            }
        });

        $this->info("Aplicado: {$empresasCreadas} empresa(s) nueva(s), {$pasantesVinculados} pasante(s) vinculado(s).");

        return self::SUCCESS;
    }

    private function claveAgrupacion(string $raw): string
    {
        $min = mb_strtolower($raw, 'UTF-8');
        $sinAcentos = strtr($min, [
            'á' => 'a', 'à' => 'a', 'ä' => 'a', 'â' => 'a',
            'é' => 'e', 'è' => 'e', 'ë' => 'e', 'ê' => 'e',
            'í' => 'i', 'ì' => 'i', 'ï' => 'i', 'î' => 'i',
            'ó' => 'o', 'ò' => 'o', 'ö' => 'o', 'ô' => 'o',
            'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'û' => 'u',
            'ñ' => 'n',
        ]);

        $soloAlnum = preg_replace('/[^a-z0-9\s]+/', ' ', $sinAcentos);
        $tokens = preg_split('/\s+/', trim((string) $soloAlnum), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        $filtrados = array_values(array_filter(
            $tokens,
            static fn (string $t): bool => ! in_array($t, self::PALABRAS_GENERICAS, true)
        ));

        $resultado = ! empty($filtrados) ? implode(' ', $filtrados) : implode(' ', $tokens);

        return trim($resultado);
    }

    private function sonClavesSimilaresDudosas(string $a, string $b): bool
    {
        if ($a === '' || $b === '' || $a === $b) {
            return false;
        }

        if (mb_strlen($a) < 4 || mb_strlen($b) < 4) {
            return false;
        }

        $dist = levenshtein($a, $b);
        $maxLen = max(strlen($a), strlen($b));
        similar_text($a, $b, $porcentaje);

        return ($dist <= 2 && $maxLen >= 5) || $porcentaje >= 80.0;
    }

    /**
     * @param  list<string>  $variantes
     */
    private function elegirNombreCanonico(array $variantes): string
    {
        usort($variantes, static function (string $x, string $y): int {
            $cmpLen = mb_strlen($y) <=> mb_strlen($x);
            if ($cmpLen !== 0) {
                return $cmpLen;
            }

            return strcmp($x, $y);
        });

        return $variantes[0];
    }
}
