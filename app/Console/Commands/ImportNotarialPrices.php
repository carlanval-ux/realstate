<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Valuations\InHouseEstimator;
use App\Valuations\NotarialPrices;
use App\Valuations\Provinces;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Loads Notariado sale prices into the panel (NotarialPrices) from a CSV: a local file, or the address of the file the
 * CGN delivers under its authorisation (VALORACIONES_NOTARIADO_URL; then it also runs monthly). Never from
 * penotariado.com, whose terms forbid automated, commercial reuse. If the source does not answer or the file is not
 * valid, nothing changes. Columns and format: docs/clarto/valoraciones.md («Notariado»).
 *
 *   php artisan clarto:notariado-importar [fichero.csv] [--url=] [--origen=]
 */
final class ImportNotarialPrices extends Command
{
    protected $signature = 'clarto:notariado-importar
        {fichero? : CSV con los precios (columnas en docs/clarto/valoraciones.md)}
        {--url= : Dirección del CSV autorizado por el CGN (por defecto VALORACIONES_NOTARIADO_URL)}
        {--origen= : Origen que se guarda con cada fila (por defecto el fichero o la dirección)}';

    protected $description = 'Importa precios medios de compraventa del Notariado (fuente de conocimiento del panel); no descarga de penotariado.com';

    private const COLUMNS = [
        'provincia' => ['provincia', 'cod_provincia', 'codigo_provincia'],
        'ine' => ['ine', 'codigo_ine', 'municipio_ine', 'cod_municipio'],
        'municipio' => ['municipio', 'nombre_municipio'],
        'codigo_postal' => ['codigo_postal', 'cp'],
        'tipo' => ['tipo', 'tipo_vivienda', 'tipo_finca'],
        'eur_m2' => ['eur_m2', 'precio_m2', 'precio_medio_m2', 'euros_m2'],
        'operaciones' => ['operaciones', 'compraventas', 'muestras', 'numero_compraventas'],
        'periodo' => ['periodo'],
        'periodo_fin' => ['periodo_fin', 'fin', 'fecha_fin', 'hasta'],
    ];

    public function handle(): int
    {
        $file = $this->argument('fichero');
        $url = $file === null ? ($this->option('url') ?: config('valoraciones.notariado.url')) : null;
        if ($file === null && blank($url)) {
            $this->info('Sin fichero ni VALORACIONES_NOTARIADO_URL: no se importa nada.');

            return self::SUCCESS;
        }
        if ($url !== null && str_ends_with((string) parse_url((string) $url, PHP_URL_HOST), 'penotariado.com')) {
            $this->error('penotariado.com no permite la descarga automatizada ni el uso comercial de sus datos (términos y condiciones): usa el fichero autorizado por el CGN.');

            return self::FAILURE;
        }

        try {
            $csv = $file !== null ? (string) file_get_contents((string) $file) : Http::timeout(60)->retry(2, 2000)->get((string) $url)->throw()->body();
        } catch (Throwable $e) {
            Log::warning('Notariado: la fuente no responde; se conservan los datos anteriores', ['origen' => $file ?? $url, 'error' => $e->getMessage()]);
            $this->error('La fuente no responde ('.mb_strimwidth($e->getMessage(), 0, 200, '…').'): se conservan los datos anteriores.');

            return self::FAILURE;
        }

        [$rows, $skipped] = $this->parse($csv);
        foreach (array_slice($skipped, 0, 20) as $line) {
            $this->warn($line);
        }
        if ($rows === []) {
            $this->error('Ninguna fila válida: no se cambia nada.');

            return self::FAILURE;
        }

        $origin = (string) ($this->option('origen') ?: ($file !== null ? basename((string) $file) : $url));
        $now = now();
        DB::transaction(function () use ($rows, $origin, $now): void {
            foreach ($rows as $row) {
                $keys = array_intersect_key($row, array_flip(['provincia', 'municipio_clave', 'codigo_postal', 'tipo_vivienda', 'periodo_fin']));
                DB::table(NotarialPrices::TABLE)->updateOrInsert($keys, [...$row, 'origen' => mb_substr($origin, 0, 255), 'importado_at' => $now]);
            }
        });
        $this->info(sprintf('Notariado: %d filas importadas (%d de código postal), %d omitidas; periodo hasta %s.', count($rows),
            count(array_filter($rows, fn (array $r): bool => $r['codigo_postal'] !== '')), count($skipped), max(array_column($rows, 'periodo_fin'))));

        return self::SUCCESS;
    }

    /** @return array{0: list<array<string, mixed>>, 1: list<string>} valid rows and the reasons of the skipped ones */
    private function parse(string $csv): array
    {
        $lines = preg_split('/\r\n|\r|\n/', ltrim($csv, "\u{FEFF}")) ?: [];
        $header = (string) array_shift($lines);
        $separator = substr_count($header, ';') >= substr_count($header, ',') ? ';' : ',';
        $names = array_map(fn (string $h): string => trim((string) preg_replace('/[^a-z0-9]+/', '_', strtolower(\Illuminate\Support\Str::ascii($h))), '_'), str_getcsv($header, $separator, '"', ''));
        $index = [];
        foreach (self::COLUMNS as $field => $aliases) {
            $found = array_values(array_intersect($aliases, $names));
            $index[$field] = $found === [] ? null : array_search($found[0], $names, true);
        }
        if ($index['eur_m2'] === null || $index['periodo_fin'] === null) {
            return [[], ['Faltan las columnas eur_m2 y periodo_fin (ver docs/clarto/valoraciones.md).']];
        }

        $rows = [];
        $skipped = [];
        foreach ($lines as $n => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = str_getcsv($line, $separator, '"', '');
            $get = fn (string $field): string => $index[$field] === null ? '' : trim((string) ($cells[$index[$field]] ?? ''));
            $postcode = preg_match('/^\d{4,5}$/', $get('codigo_postal')) ? str_pad($get('codigo_postal'), 5, '0', STR_PAD_LEFT) : '';
            $ine = preg_match('/^\d{4,5}$/', $get('ine')) ? str_pad($get('ine'), 5, '0', STR_PAD_LEFT) : null;
            $province = Provinces::code($get('provincia')) ?? Provinces::code($postcode ?: null) ?? ($ine !== null ? Provinces::code(substr($ine, 0, 2)) : null);
            $municipality = $get('municipio');
            $price = self::number($get('eur_m2'));
            $end = self::date($get('periodo_fin'));
            $reason = match (true) {
                $province === null => 'sin provincia válida',
                $postcode === '' && $ine === null && $municipality === '' => 'sin municipio ni código postal',
                $price === null || $price < 100 || $price > 20000 => 'precio €/m² fuera de rango ('.$get('eur_m2').')',
                $end === null || $end->year < 2000 || $end->isAfter(now()->addMonth()) => 'periodo_fin no válido ('.$get('periodo_fin').')',
                default => null,
            };
            if ($reason !== null) {
                $skipped[] = 'Fila '.($n + 2).": {$reason}";

                continue;
            }
            $type = mb_strtolower($get('tipo'));
            $operations = self::number($get('operaciones'));
            $rows[] = [
                'provincia' => $province,
                'ine' => $ine ?? ($postcode === '' ? InHouseEstimator::municipalityCode(null, $municipality, $province) : null),
                'municipio' => mb_substr($municipality, 0, 120),
                'municipio_clave' => mb_substr(InHouseEstimator::placeKey($municipality), 0, 120),
                'codigo_postal' => $postcode,
                'tipo_vivienda' => str_starts_with($type, 'piso') ? 'piso' : (str_starts_with($type, 'casa') ? 'casa' : 'todas'),
                'eur_m2' => round($price, 2),
                'operaciones' => $operations === null ? null : (int) $operations,
                'periodo' => mb_substr($get('periodo') ?: '12 meses hasta '.$end->format('m/Y'), 0, 120),
                'periodo_fin' => $end->toDateString(),
            ];
        }

        return [$rows, $skipped];
    }

    /** «1.530», «1530,5», «1530.5» → float */
    private static function number(string $value): ?float
    {
        $value = str_replace([' ', '€', "\u{A0}"], '', $value);
        if (str_contains($value, ',')) {
            $value = str_replace(['.', ','], ['', '.'], $value);
        } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $value)) {
            $value = str_replace('.', '', $value);
        }

        return is_numeric($value) ? (float) $value : null;
    }

    /** «2026-08», «2026-08-31», «08/2026», «31/08/2026», «2026T3» → last day of that period */
    private static function date(string $value): ?CarbonImmutable
    {
        return match (true) {
            (bool) preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m) => checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? CarbonImmutable::create((int) $m[1], (int) $m[2], (int) $m[3]) : null,
            (bool) preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $value, $m) => checkdate((int) $m[2], (int) $m[1], (int) $m[3]) ? CarbonImmutable::create((int) $m[3], (int) $m[2], (int) $m[1]) : null,
            (bool) preg_match('#^(\d{1,2})/(\d{4})$#', $value, $m) => (int) $m[1] >= 1 && (int) $m[1] <= 12 ? CarbonImmutable::create((int) $m[2], (int) $m[1], 1)->endOfMonth()->startOfDay() : null,
            default => InHouseEstimator::periodEnd($value),
        };
    }
}
