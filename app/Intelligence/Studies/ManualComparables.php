<?php

declare(strict_types=1);

namespace App\Intelligence\Studies;

use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\Models\StudyItem;
use App\Intelligence\Data\Models\Transaction;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use Carbon\Exceptions\InvalidFormatException;
use DomainException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Comparables a salesperson adds by hand (#188). No paid API is contracted (owner, 19/12/2026), so this quick entry is
 * the main way market data comes in, one at a time or several pasted rows at once: price, surface (built or useful),
 * date, source (one of SOURCES plus a detail), link and the day it was looked up. An offer is a Listing, a closed sale
 * a Transaction with its evidence (a withdrawn ad is never a sale). Both are «observado», source CLARTO, marked
 * `alta = manual`, and belong to the team: reused by all its studies, never seen by another team.
 */
final class ManualComparables
{
    public const KINDS = ['oferta', 'cierre'];

    /** What may prove a closing typed by hand (Transaction::EVIDENCE without the provider's). */
    public const EVIDENCE = ['escritura', 'notarial', 'registral', 'cierre_clarto'];

    /** Where a manual comparable was seen. «portal» needs its link; «otra» needs the detail. */
    public const SOURCES = ['lystos', 'mvi_registradores', 'portal', 'agencia', 'otra'];

    /** Columns of a pasted row, in order; only the first three are needed. */
    public const PASTE_COLUMNS = ['precio', 'superficie', 'fecha', 'enlace', 'direccion', 'barrio'];

    /** State of repair, as the valuation engine (block 3) names it. */
    public const CONDITIONS = ['a_reformar', 'buen_estado', 'reformado', 'obra_nueva'];

    /** Two comparables closer than this, with a similar surface and the same floor, may be the same home. */
    private const NEAR_METRES = 30;

    private const SURFACE_GAP = 0.05;

    /** @param array<string, mixed> $data the quick form */
    public static function create(array $data, int|string $teamId, User $user): Model
    {
        StudyFlow::authorize($user, $teamId, IntelligenceAccess::COMPARABLES);
        $source = Source::key('clarto') ?? throw new DomainException(__('inteligencia_pantallas.comparables.sin_fuente'));
        $kind = in_array($data['tipo'] ?? null, self::KINDS, true) ? $data['tipo'] : throw new DomainException(__('inteligencia_pantallas.comparables.tipo'));
        $surface = (float) ($data['superficie'] ?? 0);
        $surfaceType = ($data['superficie_tipo'] ?? 'construida') === 'util' ? 'util' : 'construida';
        $sourceText = self::sourceText($data);
        if ((float) ($data['precio'] ?? 0) <= 0 || $surface <= 0 || blank($data['fecha'] ?? null) || $sourceText === null) {
            throw new DomainException(__('inteligencia_pantallas.comparables.obligatorios'));
        }
        $link = filled($data['enlace'] ?? null) ? trim((string) $data['enlace']) : null;
        if ($link !== null && ! preg_match('#^https?://\S+$#i', $link)) {
            throw new DomainException(__('inteligencia_pantallas.comparables.enlace_mal'));
        }
        if (($data['fuente_tipo'] ?? null) === 'portal' && $link === null) {
            throw new DomainException(__('inteligencia_pantallas.comparables.enlace_portal'));
        }
        $lookedUp = filled($data['consultado_en'] ?? null) ? Carbon::parse((string) $data['consultado_en'])->startOfDay() : now()->startOfDay();
        if ($lookedUp->isFuture()) {
            throw new DomainException(__('inteligencia_pantallas.comparables.consulta_futura'));
        }
        [$lat, $lng] = self::coordinates($data);
        $origin = $kind === 'oferta' ? 'anuncio' : ($data['evidencia'] === 'escritura' ? 'escritura' : 'declarado');
        $common = [
            'team_id' => $teamId, 'source_id' => $source->getKey(), 'operacion' => ($data['operacion'] ?? 'venta') === 'alquiler' ? 'alquiler' : 'venta',
            'tipologia' => $data['tipologia'] ?? null, 'precio' => (float) $data['precio'],
            "superficie_{$surfaceType}" => $surface, "superficie_{$surfaceType}_origen" => $origin,
            'referencia_catastral' => filled($data['referencia_catastral'] ?? null) ? strtoupper(str_replace(' ', '', (string) $data['referencia_catastral'])) : null,
            'codigo_postal' => $data['codigo_postal'] ?? null, 'municipio_ine' => $data['municipio_ine'] ?? null, 'lat' => $lat, 'lng' => $lng,
            'procedencia' => Provenance::Observado, 'obtenido_en' => $lookedUp, 'licencia' => $source->licencia, 'simulado' => false,
        ];
        $attributes = array_filter([
            'alta' => 'manual', 'fuente' => $sourceText, 'fuente_tipo' => in_array($data['fuente_tipo'] ?? null, self::SOURCES, true) ? $data['fuente_tipo'] : null,
            'enlace' => $link, 'consultado_en' => $lookedUp->toDateString(), 'nota' => $data['nota'] ?? null, 'user_id' => $user->getKey(),
            // Same keys the valuation engine (block 3) reads from `atributos`.
            'conservacion' => in_array($data['conservacion'] ?? null, self::CONDITIONS, true) ? $data['conservacion'] : null,
            'ano_construccion' => self::int($data['ano_construccion'] ?? null),
        ], fn ($v): bool => $v !== null && $v !== '');
        $features = ['dormitorios' => self::int($data['dormitorios'] ?? null), 'banos' => self::int($data['banos'] ?? null),
            'planta' => filled($data['planta'] ?? null) ? (string) $data['planta'] : null, 'ascensor' => isset($data['ascensor']) && $data['ascensor'] !== '' ? $data['ascensor'] === 'si' : null];

        if ($kind === 'oferta') {
            return Listing::query()->create($common + $features + [
                'estado' => 'activo', 'direccion' => $data['direccion'] ?? null, 'distrito' => $data['distrito'] ?? null, 'barrio' => $data['barrio'] ?? null,
                'publicado_en' => $data['fecha'], 'atributos' => $attributes,
            ]);
        }
        if (! in_array($data['evidencia'] ?? null, self::EVIDENCE, true)) {
            throw new DomainException(__('inteligencia_pantallas.comparables.evidencia'));
        }

        return Transaction::query()->create($common + [
            'origen' => 'clarto', 'evidencia' => $data['evidencia'], 'fecha_cierre' => $data['fecha'],
            'atributos' => $attributes + array_filter($features + ['direccion' => $data['direccion'] ?? null, 'distrito' => $data['distrito'] ?? null, 'barrio' => $data['barrio'] ?? null],
                fn ($v): bool => $v !== null && $v !== ''),
        ]);
    }

    /**
     * Several comparables pasted at once, one per line, copied from a spreadsheet or a note: tab, «;» or «|» between
     * columns, in the order of PASTE_COLUMNS. $common holds what the rows share (kind, operation, type, source, lookup
     * date, postcode, municipality, evidence). All or nothing: if a line is wrong, nothing is saved and each bad line
     * is named.
     *
     * @param  array<string, mixed>  $common
     * @return array{guardados: int, errores: list<string>, duplicados: list<int>}
     */
    public static function paste(string $text, array $common, int|string $teamId, User $user): array
    {
        StudyFlow::authorize($user, $teamId, IntelligenceAccess::COMPARABLES);
        $rows = [];
        $errors = [];
        foreach (preg_split('/\R/', $text) ?: [] as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $cells = array_map('trim', preg_split('/\t|;|\|/', $line) ?: []);
            if ($i === 0 && ! preg_match('/\d/', $cells[0] ?? '')) {
                continue;   // a header row
            }
            $count = count(self::PASTE_COLUMNS);
            $row = array_combine(self::PASTE_COLUMNS, array_pad(array_slice($cells, 0, $count), $count, ''));
            $row['precio'] = self::number($row['precio']);
            $row['superficie'] = self::number($row['superficie']);
            $row['fecha'] = $row['fecha'] === '' ? ($common['fecha'] ?? null) : self::date($row['fecha']);
            if ($row['precio'] === null || $row['superficie'] === null || $row['fecha'] === null) {
                $errors[] = __('inteligencia_pantallas.comparables.pegar_linea', ['n' => $i + 1, 'linea' => mb_strimwidth($line, 0, 60, '…')]);

                continue;
            }
            $rows[$i + 1] = array_filter($row, fn ($v): bool => $v !== '') + $common;
        }
        if ($errors !== [] || $rows === []) {
            return ['guardados' => 0, 'errores' => $errors ?: [__('inteligencia_pantallas.comparables.pegar_vacio')], 'duplicados' => []];
        }
        $duplicates = [];
        try {
            DB::transaction(function () use ($rows, $teamId, $user, &$duplicates): void {
                foreach ($rows as $n => $row) {
                    if (self::duplicates($row, $teamId)->isNotEmpty()) {
                        $duplicates[] = $n;
                    }
                    try {
                        self::create($row, $teamId, $user);
                    } catch (DomainException $e) {
                        throw new DomainException(__('inteligencia_pantallas.comparables.pegar_fallo', ['n' => $n, 'motivo' => $e->getMessage()]));
                    }
                }
            });
        } catch (DomainException $e) {
            return ['guardados' => 0, 'errores' => [$e->getMessage()], 'duplicados' => []];
        }

        return ['guardados' => count($rows), 'errores' => [], 'duplicados' => $duplicates];
    }

    /**
     * «Lystos (consulta manual) · detail»: the source as the tables show it; null if there is none.
     *
     * @param  array<string, mixed>  $data
     */
    public static function sourceText(array $data): ?string
    {
        $kind = in_array($data['fuente_tipo'] ?? null, self::SOURCES, true) ? $data['fuente_tipo'] : null;
        $detail = trim((string) ($data['fuente'] ?? ''));
        if ($kind === null || $kind === 'otra') {
            return $detail !== '' ? $detail : null;
        }

        return __('inteligencia_pantallas.comparables.fuentes.'.$kind).($detail !== '' ? ' · '.$detail : '');
    }

    /**
     * The chosen source is one whose data may not go into client documents (block 5 filters them by
     * config inteligencia.documentos.procedencias_no_cliente; matched the same way: no case, no accents, against the
     * kind and the citation). Today: Lystos, until it allows it in writing.
     *
     * @param  array<string, mixed>  $data
     */
    public static function internalOnly(array $data): bool
    {
        $names = array_map(fn (string $name): string => Str::lower(Str::ascii($name)), [(string) ($data['fuente_tipo'] ?? ''), (string) self::sourceText($data)]);
        foreach ((array) config('inteligencia.documentos.procedencias_no_cliente', ['lystos']) as $term) {
            $term = Str::lower(Str::ascii(trim((string) $term)));
            if ($term !== '' && array_filter($names, fn (string $name): bool => str_contains($name, $term)) !== []) {
                return true;
            }
        }

        return false;
    }

    /** «245.000 €», «85,5 m²», «1.234,56» or «85.5» => a positive number, or null. */
    public static function number(string $text): ?float
    {
        $clean = preg_replace('/[^\d,.]/', '', $text) ?? '';
        $clean = match (true) {
            str_contains($clean, ',') => str_replace(['.', ','], ['', '.'], $clean),
            (bool) preg_match('/^\d{1,3}(\.\d{3})+$/', $clean) => str_replace('.', '', $clean),
            default => $clean,
        };

        return is_numeric($clean) && (float) $clean > 0 ? (float) $clean : null;
    }

    /** «19/12/2026», «19-12-26» or «2026-12-19» => Y-m-d; null if it is not a date or it is in the future. */
    public static function date(string $text): ?string
    {
        $text = trim($text);
        foreach (['d/m/Y', 'd-m-Y', 'd/m/y', 'd-m-y', 'Y-m-d'] as $format) {
            try {
                $date = Carbon::createFromFormat('!'.$format, $text);
            } catch (InvalidFormatException) {
                continue;
            }
            if ($date instanceof Carbon && $date->format($format) === $text) {
                return $date->isFuture() ? null : $date->toDateString();
            }
        }

        return null;
    }

    /**
     * Possible duplicates of what is being typed, in the team and the shared data: same cadastral reference, or the same
     * spot (NEAR_METRES) with a similar surface and the same floor.
     *
     * @param  array<string, mixed>  $data
     * @return Collection<int, Model>
     */
    public static function duplicates(array $data, int|string $teamId): Collection
    {
        $reference = strtoupper(str_replace(' ', '', (string) ($data['referencia_catastral'] ?? '')));
        [$lat, $lng] = self::coordinates($data);
        $surface = (float) ($data['superficie'] ?? 0);
        if ($reference === '' && ($lat === null || $surface <= 0)) {
            return collect();
        }
        $found = collect();
        foreach ([Listing::class, Transaction::class] as $model) {
            $query = $model::query()->where(fn ($q) => $q->whereNull('team_id')->orWhere('team_id', $teamId));
            $query->where(function ($q) use ($reference, $lat, $lng): void {
                if ($reference !== '') {
                    $q->orWhere('referencia_catastral', $reference);
                }
                if ($lat !== null && $lng !== null) {
                    $d = 0.0005;   // ≈ 55 m: narrowed in PHP
                    $q->orWhere(fn ($b) => $b->whereBetween('lat', [$lat - $d, $lat + $d])->whereBetween('lng', [$lng - $d, $lng + $d]));
                }
            });
            foreach ($query->limit(50)->get() as $row) {
                $sameReference = $reference !== '' && $row->referencia_catastral === $reference;
                $rowSurface = (float) ($row->superficie_construida ?? $row->superficie_util ?? 0);
                $rowFloor = $row->getAttribute('planta') ?? data_get($row->atributos, 'planta');
                $samePlace = $lat !== null && $row->lat !== null && MarketArea::distance($lat, $lng, (float) $row->lat, (float) $row->lng) <= self::NEAR_METRES
                    && $surface > 0 && $rowSurface > 0 && abs($rowSurface - $surface) / $surface <= self::SURFACE_GAP
                    && (blank($data['planta'] ?? null) || blank($rowFloor) || (string) $rowFloor === (string) $data['planta']);
                if ($sameReference || $samePlace) {
                    $found->push($row);
                }
            }
        }

        return $found;
    }

    /** A manual comparable may be deleted by whoever added it or a validator, and only if no study uses it. */
    public static function canDelete(Model $row, ?User $user): bool
    {
        if ($user === null || data_get($row->atributos, 'alta') !== 'manual') {
            return false;
        }
        $mine = (string) data_get($row->atributos, 'user_id') === (string) $user->getKey();
        $used = StudyItem::query()->where($row instanceof Listing ? 'listing_id' : 'transaction_id', $row->getKey())->exists();

        return ! $used && ($mine || IntelligenceAccess::allows($user, $row->team_id, IntelligenceAccess::VALIDATE));
    }

    /**
     * Coordinates typed as «39.4627, -0.3741» (copied from Google Maps) or chosen on the map.
     *
     * @param  array<string, mixed>  $data
     * @return array{0: ?float, 1: ?float}
     */
    public static function coordinates(array $data): array
    {
        if (is_numeric($data['lat'] ?? null) && is_numeric($data['lng'] ?? null)) {
            return [(float) $data['lat'], (float) $data['lng']];
        }
        if (preg_match('/^\s*(-?\d{1,2}(?:\.\d+)?)\s*[,;\s]\s*(-?\d{1,3}(?:\.\d+)?)\s*$/', (string) ($data['coordenadas'] ?? ''), $m)
            && abs((float) $m[1]) <= 90 && abs((float) $m[2]) <= 180) {
            return [(float) $m[1], (float) $m[2]];
        }

        return [null, null];
    }

    private static function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
