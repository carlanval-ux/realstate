<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Providers;

use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\Models\Transaction;
use App\Valuations\Municipalities;
use App\Valuations\Xls;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use RuntimeException;

/**
 * The file a person of the team exports from a manual consultation of the MVI of the Registradores (#219), imported as
 * registry witnesses of closed sales (clarto_ii_transactions: origen proveedor, evidencia registral, fuente mvi,
 * procedencia oficial), for that team only. The original is kept on the private disk with its sha256, who imported it
 * and the consultation date; the same file (or an overlapping export) never duplicates a witness.
 *
 * The real layout of the export is still to be confirmed with the team's first file, so columns are found by their
 * header (accents, case and spacing ignored) in .xls, .xlsx, CSV or XML: fecha and precio are required, plus superficie
 * or €/m². A row that does not fit (date, price, surface, €/m² that does not match) is refused with its reason and the
 * rest is imported.
 *
 * ponytail: no geocoding — coordinates stay empty (Catastro by referencia catastral can fill them later); a municipality
 * name is matched against the INE list inside the province of its postcode (or of --municipio).
 */
final class MviImport
{
    public const SOURCE = 'mvi';

    public const CITATION = 'MVI – Colegio de Registradores';

    /** The clarto_ii_sources row, created on the first import if #221 has not seeded it yet (that issue owns it after). */
    public const SOURCE_ROW = [
        'nombre' => self::CITATION, 'tipo_dato' => 'testigos de compraventas inscritas (consulta manual)', 'procedencia' => 'oficial',
        'licencia' => 'Certificado personal de quien consulta: uso interno y citado en documentos, sin publicar la base.',
        'estado' => 'activa', 'conservacion_dias' => null, 'atribucion' => self::CITATION,
        'notas' => 'Se consulta a mano y se importa el fichero que exporta el MVI (#219).',
        'usos' => ['almacenar' => 'si', 'mostrar_equipo' => 'si', 'mostrar_cliente' => 'si', 'pdf_terceros' => 'si', 'ia' => 'pendiente', 'entrenamiento' => 'no'],
    ];

    /** Field => headers that name it, normalised (lowercase, no accents, letters and digits only). */
    private const COLUMNS = [
        'fecha' => ['fecha', 'fechainscripcion', 'fechadeinscripcion', 'fechaescritura', 'fechadeescritura', 'fechatransmision', 'fechaoperacion', 'fechacompraventa', 'fechadocumento', 'periodo'],
        'precio' => ['precio', 'preciodeclarado', 'preciocompraventa', 'preciototal', 'precioeur', 'precioeuros', 'importe', 'valordeclarado'],
        'superficie' => ['superficie', 'superficieconstruida', 'supconstruida', 'superficiem2', 'm2construidos', 'm2', 'superficieregistral'],
        'superficie_util' => ['superficieutil', 'suputil', 'm2utiles'],
        'eur_m2' => ['preciom2', 'eurm2', 'eurom2', 'eurosm2', 'preciometrocuadrado', 'preciopormetro', 'valorm2', 'preciounitario'],
        'direccion' => ['direccion', 'domicilio', 'situacion', 'emplazamiento', 'calle', 'via'],
        'numero' => ['numero', 'num'],
        'planta' => ['planta'],
        'municipio' => ['municipio', 'localidad', 'poblacion', 'ciudad'],
        'codigo_postal' => ['codigopostal', 'cp'],
        'referencia_catastral' => ['referenciacatastral', 'refcatastral', 'rc'],
        'ano_construccion' => ['anoconstruccion', 'anodeconstruccion', 'anoconst'],
        'tipologia' => ['tipologia', 'tipo', 'tipoinmueble', 'tipodeinmueble', 'clase', 'uso'],
    ];

    /** @var array<string, list<array{nombre: string, ine: string, catastro: null}>> INE entries by province (reference data) */
    private static array $entries = [];

    /**
     * @return array{importacion: int, importadas: int, repetidas: int, rechazadas: int, rechazos: list<array{fila: int, motivo: string}>}
     *
     * @throws RuntimeException when the file cannot be read or lacks the required columns (nothing is imported)
     */
    public static function import(string $bytes, string $name, int $teamId, ?int $userId, DateTimeInterface $consultation, ?string $municipioIne = null): array
    {
        $rows = self::rows($bytes, $name);
        $consulted = CarbonImmutable::instance($consultation)->startOfDay();
        $sha = hash('sha256', $bytes);
        $source = Source::query()->firstOrCreate(['clave' => self::SOURCE], self::SOURCE_ROW);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION)) ?: 'bin';
        $path = "inteligencia/mvi/{$teamId}/{$sha}.{$extension}";
        if (! Storage::disk('local')->exists($path)) {
            Storage::disk('local')->put($path, $bytes);
        }

        return DB::transaction(function () use ($rows, $consulted, $sha, $source, $path, $name, $teamId, $userId, $municipioIne): array {
            $key = ['team_id' => $teamId, 'fuente' => self::SOURCE, 'sha256' => $sha];
            $importId = (int) (DB::table('clarto_ii_imports')->where($key)->value('id')
                ?? DB::table('clarto_ii_imports')->insertGetId([...$key, 'user_id' => $userId, 'nombre' => $name, 'ruta' => $path,
                    'consultado_en' => $consulted->toDateString(), 'created_at' => now(), 'updated_at' => now()]));

            $summary = ['importacion' => $importId, 'importadas' => 0, 'repetidas' => 0, 'rechazadas' => 0, 'rechazos' => []];
            foreach ($rows as [$row, $data]) {
                $witness = self::witness($data, $consulted, $municipioIne);
                if (is_string($witness)) {
                    $summary['rechazadas']++;
                    $summary['rechazos'][] = ['fila' => $row, 'motivo' => $witness];

                    continue;
                }
                $id = 'mvi:'.sha1(implode('|', [$witness['fecha_cierre'], $witness['precio'], $witness['superficie_construida'] ?? $witness['superficie_util'],
                    mb_strtolower((string) ($witness['atributos']['direccion'] ?? '')), $witness['referencia_catastral'], $witness['municipio_ine']]));
                if (Transaction::query()->where('source_id', $source->getKey())->where('team_id', $teamId)->where('id_externo', $id)->exists()) {
                    $summary['repetidas']++;

                    continue;
                }
                Transaction::query()->create([...$witness, 'team_id' => $teamId, 'source_id' => $source->getKey(), 'origen' => 'proveedor',
                    'evidencia' => 'registral', 'id_externo' => $id, 'operacion' => 'venta', 'procedencia' => Provenance::Oficial,
                    'obtenido_en' => $consulted, 'licencia' => $source->licencia, 'simulado' => false,
                    'atributos' => [...$witness['atributos'], 'cita' => self::CITATION, 'fecha_consulta' => $consulted->toDateString(), 'importacion_id' => $importId, 'fila' => $row]]);
                $summary['importadas']++;
            }

            DB::table('clarto_ii_imports')->where('id', $importId)->update(['importadas' => $summary['importadas'], 'repetidas' => $summary['repetidas'],
                'rechazadas' => $summary['rechazadas'], 'rechazos' => json_encode($summary['rechazos'], JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);

            return $summary;
        });
    }

    /**
     * The data rows of the file under their field names, with the row number a person sees in the spreadsheet.
     *
     * @return list<array{0: int, 1: array<string, mixed>}>
     */
    public static function rows(string $bytes, string $name): array
    {
        $table = self::table($bytes, strtolower(pathinfo($name, PATHINFO_EXTENSION)));
        $header = null;
        $map = [];
        foreach (array_slice($table, 0, 30, true) as $i => $cells) {
            $found = self::header($cells);
            if (count($found) > count($map)) {
                [$header, $map] = [$i, $found];
            }
        }
        $missing = array_values(array_diff(['fecha', 'precio'], $map));
        if (! in_array('superficie', $map, true) && ! in_array('superficie_util', $map, true) && ! in_array('eur_m2', $map, true)) {
            $missing[] = 'superficie o €/m²';
        }
        if ($missing !== []) {
            throw new RuntimeException('No encuentro las columnas del MVI en «'.$name.'»: falta '.implode(', ', $missing).'.');
        }

        $out = [];
        foreach ($table as $i => $cells) {
            if ($i <= $header) {
                continue;
            }
            $data = [];
            foreach ($map as $column => $field) {
                $data[$field] = $cells[$column] ?? null;
            }
            if (array_filter($data, fn (mixed $v): bool => trim(self::text($v)) !== '') !== []) {
                $out[] = [$i + 1, $data];
            }
        }

        return $out;
    }

    /**
     * One witness ready for clarto_ii_transactions, or why the row is refused.
     *
     * @param  array<string, mixed>  $r
     * @return array<string, mixed>|string
     */
    private static function witness(array $r, CarbonImmutable $consulted, ?string $defaultIne): array|string
    {
        [$date, $precision] = self::date($r['fecha'] ?? null) ?? [null, null];
        if ($date === null) {
            return 'fecha no válida («'.self::text($r['fecha'] ?? '').'»)';
        }
        if ($date->greaterThan($consulted->endOfDay())) {
            return 'fecha posterior a la consulta ('.$date->toDateString().')';
        }
        if ($date->year < 1990) {
            return 'fecha anterior a 1990 ('.$date->toDateString().')';
        }
        $price = self::number($r['precio'] ?? null);
        if ($price === null || $price < 1000) {
            return 'precio no válido («'.self::text($r['precio'] ?? '').'»)';
        }
        $built = self::number($r['superficie'] ?? null);
        $useful = self::number($r['superficie_util'] ?? null);
        $fileEurM2 = self::number($r['eur_m2'] ?? null);
        if ($built === null && $useful === null && $fileEurM2 !== null && $fileEurM2 > 0) {
            $built = round($price / $fileEurM2, 2);
        }
        $area = $built ?? $useful;
        if ($area === null || $area < 10 || $area > 100000) {
            return 'superficie no válida («'.self::text($r['superficie'] ?? $r['superficie_util'] ?? '').'»)';
        }
        $eurM2 = $price / $area;
        if ($fileEurM2 !== null && abs($eurM2 - $fileEurM2) > 0.05 * $fileEurM2) {
            return sprintf('precio, superficie y €/m² no cuadran (%s €/m² calculados, %s en el fichero)', number_format($eurM2, 0, ',', '.'), number_format($fileEurM2, 0, ',', '.'));
        }
        if ($eurM2 < 50 || $eurM2 > 50000) {
            return sprintf('€/m² fuera de rango (%s)', number_format($eurM2, 0, ',', '.'));
        }

        $postcode = preg_match('/^\d{4,5}$/', trim(self::text($r['codigo_postal'] ?? ''))) ? str_pad(trim(self::text($r['codigo_postal'])), 5, '0', STR_PAD_LEFT) : null;
        $reference = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', self::text($r['referencia_catastral'] ?? '')));
        $year = (int) self::number($r['ano_construccion'] ?? null);
        $written = trim(self::text($r['tipologia'] ?? ''));
        $address = trim(self::text($r['direccion'] ?? '').' '.self::text($r['numero'] ?? ''));
        $address = (string) preg_replace('/\s+/u', ' ', $address);

        return [
            'precio' => round($price, 2),
            'fecha_cierre' => $date->toDateString(),
            'superficie_construida' => $built,
            'superficie_construida_origen' => $built === null ? null : 'escritura',
            'superficie_util' => $useful,
            'superficie_util_origen' => $useful === null ? null : 'escritura',
            'tipologia' => self::type($written),
            'referencia_catastral' => in_array(strlen($reference), [14, 20], true) ? $reference : null,
            'codigo_postal' => $postcode,
            'municipio_ine' => self::municipality(trim(self::text($r['municipio'] ?? '')), $postcode, $defaultIne),
            'atributos' => array_filter([
                'direccion' => mb_strtoupper($address) === $address ? mb_convert_case(mb_strtolower($address), MB_CASE_TITLE) : $address,
                'municipio' => trim(self::text($r['municipio'] ?? '')),
                'planta' => trim(self::text($r['planta'] ?? '')),
                'eur_m2' => round($eurM2, 2),
                'eur_m2_fichero' => $fileEurM2,
                'ano_construccion' => $year >= 1700 && $year <= (int) date('Y') ? $year : null,
                'tipo_mvi' => $written,
                'fecha_precision' => $precision,
            ], fn (mixed $v): bool => $v !== null && $v !== ''),
        ];
    }

    /** @return array{0: CarbonImmutable, 1: string}|null the date and its precision (dia, mes, trimestre) */
    private static function date(mixed $value): ?array
    {
        if ($value instanceof DateTimeInterface) {
            return [CarbonImmutable::instance($value)->startOfDay(), 'dia'];
        }
        $text = trim(self::text($value));
        if (preg_match('/^\d{5}(\.\d+)?$/', $text) && (float) $text > 20000 && (float) $text < 80000) {
            return [CarbonImmutable::create(1899, 12, 30)->addDays((int) $text), 'dia'];   // Excel serial
        }
        $ymd = match (true) {
            (bool) preg_match('/^(\d{1,2})[\/.-](\d{1,2})[\/.-](\d{4}|\d{2})$/', $text, $m) => [(int) $m[3] < 100 ? 2000 + (int) $m[3] : (int) $m[3], (int) $m[2], (int) $m[1], 'dia'],
            (bool) preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $text, $m) => [(int) $m[1], (int) $m[2], (int) $m[3], 'dia'],
            (bool) preg_match('/^(\d{1,2})[\/-](\d{4})$/', $text, $m) => [(int) $m[2], (int) $m[1], 1, 'mes'],
            (bool) preg_match('/^(\d{4})[\/-](\d{1,2})$/', $text, $m) => [(int) $m[1], (int) $m[2], 1, 'mes'],
            (bool) preg_match('/^(\d{4})\s*[\/-]?\s*T([1-4])$/i', $text, $m) => [(int) $m[1], 3 * (int) $m[2] - 2, 1, 'trimestre'],
            default => null,
        };
        if ($ymd === null || ! checkdate($ymd[1], $ymd[2], $ymd[0])) {
            return null;
        }

        return [CarbonImmutable::create($ymd[0], $ymd[1], $ymd[2]), $ymd[3]];
    }

    /** «185.000,00 €», «185000», «1.234,5 m²» or a spreadsheet number; null when it is not one. */
    private static function number(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        $text = (string) preg_replace('/[^\d.,-]/', '', self::text($value));
        if (str_contains($text, ',')) {
            $text = str_replace(['.', ','], ['', '.'], $text);
        } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $text)) {
            $text = str_replace('.', '', $text);
        }

        return is_numeric($text) ? (float) $text : null;
    }

    private static function text(mixed $value): string
    {
        return match (true) {
            $value instanceof DateTimeInterface => $value->format('Y-m-d'),
            is_bool($value) => $value ? '1' : '',
            is_scalar($value) => (string) $value,
            default => '',
        };
    }

    /** The family of a written type: piso, casa, local, garaje, trastero, oficina, nave, suelo; null when it only says «vivienda». */
    private static function type(string $written): ?string
    {
        $k = Str::lower(Str::ascii($written));

        return match (true) {
            $k === '' || $k === 'vivienda' => null,
            (bool) preg_match('/unifamiliar|chalet|casa|adosad|pareado|aislad/', $k) => 'casa',
            (bool) preg_match('/piso|apartamento|colectiva|atico|duplex|estudio|plurifamiliar/', $k) => 'piso',
            str_contains($k, 'local') => 'local',
            (bool) preg_match('/garaje|aparcamiento|plaza/', $k) => 'garaje',
            str_contains($k, 'trastero') => 'trastero',
            str_contains($k, 'oficina') => 'oficina',
            str_contains($k, 'nave') => 'nave',
            (bool) preg_match('/solar|suelo|terreno|parcela/', $k) => 'suelo',
            default => Str::limit($k, 30, ''),
        };
    }

    /** The INE code of a written municipality inside the province of the postcode (or of the default), else the default. */
    private static function municipality(string $name, ?string $postcode, ?string $default): ?string
    {
        if ($name === '') {
            return $default;
        }
        $province = $postcode !== null ? substr($postcode, 0, 2) : ($default !== null ? substr($default, 0, 2) : '');
        if (! isset(self::$entries[$province])) {
            self::$entries[$province] = [];
            foreach (Municipalities::ine() as $ine => $nombre) {
                $ine = str_pad((string) $ine, 5, '0', STR_PAD_LEFT);   // JSON keys like 46220 come back as integers
                if (str_starts_with($ine, $province)) {
                    self::$entries[$province][] = ['nombre' => (string) $nombre, 'ine' => $ine, 'catastro' => null];
                }
            }
        }

        return Municipalities::best(self::$entries[$province], $name)['ine'] ?? null;
    }

    /** @return array<int, list<mixed>> row index => cells */
    private static function table(string $bytes, string $extension): array
    {
        return match (true) {
            str_starts_with($bytes, "\xD0\xCF\x11\xE0") => self::largest(Xls::read($bytes)),
            str_starts_with($bytes, 'PK') => self::xlsx($bytes),
            $extension === 'xml' || str_starts_with(ltrim($bytes, "\xEF\xBB\xBF \t\r\n"), '<') => self::xml($bytes),
            default => self::csv($bytes),
        };
    }

    /**
     * @param  array<array-key, array<int, array<int, mixed>>>  $sheets
     * @return array<int, list<mixed>>
     */
    private static function largest(array $sheets): array
    {
        $best = [];
        foreach ($sheets as $rows) {
            if (count($rows) > count($best)) {
                $best = $rows;
            }
        }
        ksort($best);

        return array_map(function (array $cells): array {
            $out = array_fill(0, $cells === [] ? 0 : max(array_keys($cells)) + 1, null);

            return array_replace($out, $cells);
        }, $best);
    }

    /** @return array<int, list<mixed>> */
    private static function xlsx(string $bytes): array
    {
        $tmp = (string) tempnam(sys_get_temp_dir(), 'mvi');
        file_put_contents($tmp, $bytes);
        $sheets = [];
        try {
            $reader = new XlsxReader();
            $reader->open($tmp);
            foreach ($reader->getSheetIterator() as $s => $sheet) {
                foreach ($sheet->getRowIterator() as $row) {
                    $sheets[$s][] = $row->toArray();
                }
            }
            $reader->close();
        } catch (\Throwable $e) {
            throw new RuntimeException('No puedo leer el Excel: '.$e->getMessage(), 0, $e);
        } finally {
            @unlink($tmp);
        }

        return self::largest($sheets);
    }

    /** @return array<int, list<mixed>> */
    private static function csv(string $bytes): array
    {
        $bytes = (string) preg_replace('/^\xEF\xBB\xBF/', '', $bytes);
        if (! mb_check_encoding($bytes, 'UTF-8')) {
            $bytes = (string) mb_convert_encoding($bytes, 'UTF-8', 'Windows-1252');
        }
        $lines = preg_split('/\r\n|\n|\r/', $bytes) ?: [];
        $head = implode("\n", array_slice($lines, 0, 30));   // titles before the header must not decide
        $delimiter = collect([';', ',', "\t"])->sortByDesc(fn (string $d): int => substr_count($head, $d))->first();

        return array_map(fn (string $line): array => str_getcsv($line, $delimiter, '"', ''), $lines);
    }

    /**
     * Every element whose attributes or leaf children name at least three known columns is one row.
     *
     * @return array<int, list<mixed>>
     */
    private static function xml(string $bytes): array
    {
        if (stripos($bytes, '<!DOCTYPE') !== false) {
            throw new RuntimeException('El XML declara un DOCTYPE: no se importa por seguridad.');
        }
        $doc = new DOMDocument();
        if (! @$doc->loadXML($bytes, LIBXML_NONET)) {
            throw new RuntimeException('El XML no se puede leer.');
        }
        $records = [];
        foreach ($doc->getElementsByTagName('*') as $element) {
            $fields = [];
            foreach ($element->attributes ?? [] as $attribute) {
                $fields[$attribute->nodeName] = $attribute->nodeValue;
            }
            foreach ($element->childNodes as $child) {
                if ($child instanceof DOMElement && ! array_filter(iterator_to_array($child->childNodes), fn ($n): bool => $n instanceof DOMElement)) {
                    $fields[$child->localName] = trim($child->textContent);
                }
            }
            if (count(self::header(array_keys($fields))) >= 3) {
                $records[] = $fields;
            }
        }
        $keys = array_values(array_unique(array_merge([], ...array_map('array_keys', $records))));

        return [$keys, ...array_map(fn (array $r): array => array_map(fn (string $k): mixed => $r[$k] ?? null, $keys), $records)];
    }

    /**
     * @param  array<int, mixed>  $cells
     * @return array<int, string> column index => field (first column wins)
     */
    private static function header(array $cells): array
    {
        $map = [];
        foreach ($cells as $i => $cell) {
            $key = (string) preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii(self::text($cell))));
            foreach (self::COLUMNS as $field => $names) {
                if ($key !== '' && in_array($key, $names, true) && ! in_array($field, $map, true)) {
                    $map[$i] = $field;
                    break;
                }
            }
        }

        return $map;
    }
}
