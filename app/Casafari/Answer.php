<?php

declare(strict_types=1);

namespace App\Casafari;

use App\Filament\Intelligence\StudyReport;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/** Any answer of CASAFARI's, made readable: what goes in a table, how each field is called and how each value is written. */
final class Answer
{
    /** The columns of a table on screen, the most telling first. The CSV has them all. */
    private const FIRST = ['name', 'title', 'trading_name', 'location_name', 'address', 'location.name', 'municipality', 'type', 'operation', 'price.amount', 'price', 'sale_price', 'rent_price', 'price.per_sqm', 'value',
        'total_area_sqm', 'living_area_sqm', 'total_area', 'area', 'bedrooms', 'bathrooms', 'properties', 'share', 'portfolio_value', 'days_on_market', 'status', 'date_start', 'url', 'property_url'];

    private const COLUMNS = 9;

    /** Contacts published in the adverts are not kept: only what the home is. An agency's own phone is, being a firm's. */
    public static function withoutContacts(mixed $value, bool $keep = false): mixed
    {
        if ($keep || ! is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $inner) {
            if (is_string($key) && ! is_bool($inner) && preg_match('/(^|_)(contacts?|phones?|telephones?|emails?|whatsapp|owners?)($|_)/i', $key) === 1) {
                continue;
            }
            // A phone written in the advert's own words.
            $out[$key] = $key === 'description' && is_string($inner) ? preg_replace('/(?<!\d)(?:\+?34[\s.-]?)?[6-9]\d{2}(?:[\s.-]?\d){6}(?!\d)/', '…', $inner) : self::withoutContacts($inner);
        }

        return $out;
    }

    /** @phpstan-assert-if-true list<array<string, mixed>> $value */
    public static function isTable(mixed $value): bool
    {
        return is_array($value) && $value !== [] && array_is_list($value) && array_filter($value, fn (mixed $row): bool => ! is_array($row) || array_is_list($row)) === [];
    }

    /** The longest table of an answer: its results. @return list<array<string, mixed>> */
    public static function mainList(mixed $value, int $depth = 0): array
    {
        if (self::isTable($value)) {
            return $value;
        }
        $best = [];
        foreach (is_array($value) && $depth < 4 ? $value : [] as $inner) {
            $list = self::mainList($inner, $depth + 1);
            $best = count($list) > count($best) ? $list : $best;
        }

        return $best;
    }

    /**
     * Rows with everything at one level («price.amount»), and the fields they have.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{columns: list<string>, rows: list<array<string, scalar|null>>}
     */
    public static function table(array $rows, bool $all = false): array
    {
        $flat = array_map(fn (array $row): array => self::flat($row), $rows);
        $columns = array_values(array_unique(array_merge(...array_map(array_keys(...), $flat ?: [[]]))));
        $filled = array_values(array_filter($columns, fn (string $c): bool => array_filter(array_column($flat, $c), fn (mixed $v): bool => $v !== null && $v !== '') !== []));
        if ($all) {
            return ['columns' => $filled, 'rows' => $flat];
        }
        $shown = array_filter($filled, fn (string $c): bool => preg_match('/(^|[._])(id|ids|lat|lon|lng|latitude|longitude|currency|country)$/', $c) !== 1);

        return ['columns' => array_slice([...array_values(array_intersect(self::FIRST, $shown)), ...array_values(array_diff($shown, self::FIRST))], 0, self::COLUMNS), 'rows' => $flat];
    }

    /** «total_area_sqm» → «Superficie total»; a field without a translation is written as it comes, without its underscores. */
    public static function label(string $field): string
    {
        $parts = explode('.', $field);
        $name = (string) array_pop($parts);
        $word = Lang::has('casafari_api.campos.'.$name) ? __('casafari_api.campos.'.$name) : Str::ucfirst(str_replace('_', ' ', $name));

        return in_array($name, ['name', 'value', 'min', 'max', 'amount', 'per_sqm'], true) && $parts !== [] ? self::label((string) end($parts)).($name === 'per_sqm' ? ' €/m²' : (in_array($name, ['min', 'max'], true) ? ' · '.$word : '')) : $word;
    }

    /** An option of a form or of an answer: «very-good» → «Muy bueno». */
    public static function word(string $value): string
    {
        if (preg_match('/^[a-z0-9]+([_-][a-z0-9]+)*$/', $value) !== 1) {
            return $value;
        }

        return Lang::has('casafari_api.valores.'.$value) ? __('casafari_api.valores.'.$value) : (preg_match('/\d/', $value) === 1 ? $value : Str::ucfirst(str_replace(['_', '-'], ' ', $value)));
    }

    public static function text(string $field, mixed $value): string
    {
        $name = str_contains($field, '.') ? $field : '.'.$field;

        return match (true) {
            $value === null, $value === '' => '—',
            is_bool($value) => __('casafari_api.'.($value ? 'si' : 'no')),
            is_numeric($value) && ! is_string($value) && preg_match('/(price|amount|_eur|value|sqm_price)(_|\.|$)/', $name) === 1 && preg_match('/(count|pct|share|year|days|area)/', $name) !== 1 => $value >= 100 ? StudyReport::euros($value) : number_format((float) $value, 2, ',', '.'),
            is_numeric($value) && preg_match('/(year|id|code|postcode|lat|lon|lng|latitude|longitude)$/', $name) === 1 => (string) $value,
            is_int($value), is_float($value) => number_format((float) $value, floor((float) $value) === (float) $value ? 0 : 2, ',', '.'),
            is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}/', $value) === 1 => (string) rescue(fn (): string => Carbon::parse($value)->format('d/m/Y'), $value, false),
            default => self::word((string) $value),
        };
    }

    public static function link(mixed $value): ?string
    {
        return is_string($value) && preg_match('#^https?://[^\s]+$#i', $value) === 1 ? $value : null;
    }

    /**
     * The question that opens a result: the home in full, the agency, the premises.
     *
     * @param  array<string, scalar|null>  $row
     * @return array{h: string, datos: array<string, mixed>}|null
     */
    public static function follow(string $tool, array $row): ?array
    {
        $id = (string) ($row['id'] ?? $row['property_id'] ?? '');

        return match (true) {
            in_array($tool, ['buscar_locales', 'afinar_locales'], true) && $id !== '' => ['h' => 'ficha_local', 'datos' => ['id' => $id]],
            $tool === 'fichas_compartidas' && filled($row['smartlink_id'] ?? $id) => ['h' => 'visitas_ficha', 'datos' => ['smartlink_id' => $row['smartlink_id'] ?? $id]],
            filled($row['agency_id'] ?? null) && $tool !== 'ficha_agencia' => ['h' => 'ficha_agencia', 'datos' => ['agency_id' => $row['agency_id']]],
            str_starts_with((string) ($row['property_id'] ?? $id), 'prop_') => ['h' => 'ficha_inmueble', 'datos' => ['property_id' => $row['property_id'] ?? $id]],
            default => null,
        };
    }

    /** The results with every field, for a spreadsheet. A cell that starts like a formula is written as text. */
    public static function csv(mixed $answer): string
    {
        ['columns' => $columns, 'rows' => $rows] = self::table(self::mainList($answer), true);
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_map(self::label(...), $columns), ';', '"', '');
        foreach ($rows as $row) {
            fputcsv($out, array_map(function (string $c) use ($row): string {
                $value = $row[$c] ?? '';
                $text = is_bool($value) ? __('casafari_api.'.($value ? 'si' : 'no')) : (is_float($value) ? str_replace('.', ',', (string) $value) : (string) $value);

                return ! is_numeric($value) && preg_match('/^[=+\-@\t\r]/', $text) === 1 ? "'".$text : $text;
            }, $columns), ';', '"', '');
        }
        rewind($out);

        return (string) stream_get_contents($out);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, scalar|null>
     */
    private static function flat(array $row, string $before = ''): array
    {
        $out = [];
        foreach ($row as $key => $value) {
            if (is_array($value) && ! array_is_list($value) && substr_count($before, '.') < 2) {
                $out += self::flat($value, $before.$key.'.');
            } elseif (is_array($value)) {
                $words = array_filter($value, is_scalar(...));
                $out[$before.$key] = count($words) === count($value) && $value !== [] ? implode(', ', array_map(fn (mixed $v): string => self::word((string) $v), $words)) : null;
            } else {
                $out[$before.$key] = $value;
            }
        }

        return $out;
    }
}
