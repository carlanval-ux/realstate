<?php

declare(strict_types=1);

namespace App\Valuations;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Knowledge source of the panel: mean sale prices (€/m²) of dwellings sold before a notary, by municipality and
 * postcode, as published by the Consejo General del Notariado (table clarto_notarial_prices, filled by
 * `clarto:notariado-importar`).
 *
 * The Portal Estadístico del Notariado (penotariado.com) only allows personal, non-commercial use and forbids putting its
 * data into databases or making it public without the CGN's express authorisation; it has no open data or public API.
 * So nothing here downloads from it, and until the CGN authorises CLARTO (VALORACIONES_NOTARIADO_AUTORIZADO) the
 * figures never price a valuation: they are a reference for the team (review «contexto», calculation «contraste_notariado»).
 */
final class NotarialPrices
{
    public const TABLE = 'clarto_notarial_prices';

    public const SOURCE = 'notariado_panel';

    public static function authorized(): bool
    {
        return (bool) config('valoraciones.notariado.autorizado', false);
    }

    /** @return array{nombre: string, tipo: string, uso: string, licencia: string, url: string} */
    public static function source(): array
    {
        $portal = (array) (InHouseEstimator::data()['fuentes']['notariado'] ?? []);

        return [
            'nombre' => 'Consejo General del Notariado · precio medio de compraventa de vivienda ante notario',
            'tipo' => 'compraventa',
            'uso' => self::authorized() ? 'autorizado' : 'pendiente_licencia',
            'licencia' => (string) (config('valoraciones.notariado.licencia') ?: ($portal['licencia'] ?? 'Uso sujeto a autorización del Consejo General del Notariado')),
            'url' => (string) ($portal['url'] ?? 'https://penotariado.com'),
        ];
    }

    /**
     * Series for a dwelling, best first: its postcode, then its municipality (INE code or name); within each, the
     * latest period first and the dwelling's type (pisos/casas) before «todas». Shaped like the snapshot's series.
     *
     * @param  array<string, mixed>  $s  the subject (ValuationEngine::subject())
     * @return list<array<string, mixed>>
     */
    public static function forSubject(array $s, ?string $code, ?string $province): array
    {
        $postcode = preg_match('/^\d{5}$/', (string) ($s['codigo_postal'] ?? '')) ? (string) $s['codigo_postal'] : null;
        $key = InHouseEstimator::placeKey((string) ($s['municipio'] ?? ''));
        $type = ($s['tipo'] ?? null) === 'casa' ? 'casa' : 'piso';
        if ($postcode === null && $code === null && $key === '') {
            return [];
        }
        // A missing table (migration not run yet) must not stop a valuation.
        $rows = rescue(fn () => DB::table(self::TABLE)->whereIn('tipo_vivienda', [$type, 'todas'])
            ->where(fn ($q) => $q->when($postcode !== null, fn ($q) => $q->orWhere('codigo_postal', $postcode))
                ->when($code !== null || $key !== '', fn ($q) => $q->orWhere(fn ($q) => $q->where('codigo_postal', '')->where(fn ($q) => $q
                    ->when($code !== null, fn ($q) => $q->orWhere('ine', $code))
                    ->when($key !== '', fn ($q) => $q->orWhere(fn ($q) => $q->where('municipio_clave', $key)->when($province !== null, fn ($q) => $q->where('provincia', $province))))))))
            ->get(), collect(), report: false);
        $source = self::source();

        return $rows->sortBy(fn (object $r): array => [$r->codigo_postal === '' ? 1 : 0, -strtotime((string) $r->periodo_fin), $r->tipo_vivienda === 'todas' ? 1 : 0])
            ->map(fn (object $r): array => [
                'fuente' => self::SOURCE, 'tipo' => 'compraventa', 'uso' => $source['uso'],
                'eur_m2' => (float) $r->eur_m2, 'muestras' => $r->operaciones === null ? null : (int) $r->operaciones,
                'periodo' => (string) $r->periodo, 'fin' => CarbonImmutable::parse((string) $r->periodo_fin)->startOfDay(),
                'nivel' => $r->codigo_postal === '' ? 1 : 0,
                'ambito' => trim(($r->municipio !== '' ? $r->municipio : 'Código postal').($r->codigo_postal !== '' ? ' (CP '.$r->codigo_postal.')' : ''))
                    .($r->tipo_vivienda === 'todas' ? '' : ' · '.($r->tipo_vivienda === 'casa' ? 'casas' : 'pisos')),
                'tipo_vivienda' => (string) $r->tipo_vivienda, 'origen' => (string) $r->origen,
                'importado' => CarbonImmutable::parse((string) $r->importado_at)->format('d/m/Y'),
            ])->values()->all();
    }

    /**
     * Notariado figures as the team reads them next to a review or a calculation: the zone's mean × the surface, with
     * no adjustment, and where it comes from.
     *
     * @param  list<array<string, mixed>>  $series  from forSubject()
     * @return list<array<string, mixed>>
     */
    public static function reference(array $series, float $m2): array
    {
        $eur = fn (float $v): string => number_format($v, 0, ',', '.');

        return array_map(fn (array $x): array => [
            'ambito' => $x['ambito'], 'eur_m2' => $x['eur_m2'], 'operaciones' => $x['muestras'], 'periodo' => $x['periodo'],
            'importado' => $x['importado'], 'origen' => $x['origen'], 'orientativo_eur' => (int) (round($x['eur_m2'] * $m2 / 1000) * 1000),
            'texto' => 'Notariado (compraventas ante notario), '.$x['ambito'].', '.$x['periodo'].': '.$eur($x['eur_m2']).' €/m²'
                .($x['muestras'] !== null ? ' ('.$eur((float) $x['muestras']).' compraventas)' : '').' × '.rtrim(rtrim(number_format($m2, 1, ',', '.'), '0'), ',').' m² ≈ '
                .$eur(round($x['eur_m2'] * $m2 / 1000) * 1000).' € sin ajustes. '
                .($x['uso'] === 'autorizado' ? 'Fuente autorizada.' : 'Referencia para la valoración del equipo: su uso automático requiere autorización del Consejo General del Notariado.'),
        ], collect($series)->unique('nivel')->values()->all());   // the best postcode and municipal figures
    }
}
