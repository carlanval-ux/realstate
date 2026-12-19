<?php

declare(strict_types=1);

use App\Intelligence\Analytics\Market\IndicatorSheet;
use App\Intelligence\Analytics\Market\MarketIndicators;
use App\Intelligence\Analytics\Market\MarketSample;
use App\Intelligence\Analytics\Market\OfficialPoint;
use App\Intelligence\Analytics\Market\Statistics;
use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Listing;

/* Casos dorados calculados a mano. Datos SINTÉTICOS de prueba, no de mercado. Fecha de cálculo: 01/12/2026. */

function b3m_date(): DateTimeImmutable
{
    return new DateTimeImmutable('2026-12-01');
}

function b3m_offer(int $i, float $price, array $extra = []): MarketSample
{
    return new MarketSample(...['id' => "o{$i}", 'tipo' => MarketSample::OFFER, 'precio' => $price, 'fecha' => new DateTimeImmutable('2026-11-01'),
        'fuente' => 'Inventario CLARTO', 'superficieConstruida' => 100.0, ...$extra]);
}

function b3m_closing(int $i, float $price, array $extra = []): MarketSample
{
    return new MarketSample(...['id' => "t{$i}", 'tipo' => MarketSample::CLOSING, 'precio' => $price, 'fecha' => new DateTimeImmutable('2026-10-01'),
        'fuente' => 'Notariado', 'superficieConstruida' => 100.0, 'evidencia' => 'notarial', ...$extra]);
}

/** Diez ofertas activas de 100 m² a 100.000, 110.000 … 190.000 € (1.000 a 1.900 €/m²). */
function b3m_golden(): array
{
    return array_map(fn (int $i): MarketSample => b3m_offer($i, 100000 + $i * 10000), range(0, 9));
}

it('sin datos no da ninguna cifra salvo el recuento, y explica por qué', function (): void {
    $sheets = (new MarketIndicators())->compute([], [], b3m_date());

    expect($sheets['oferta_muestras']->valor)->toBe(0)
        ->and($sheets['oferta_muestras']->fiabilidad)->toBe('insuficiente');
    foreach (['oferta_precio_medio', 'oferta_precio_mediano', 'oferta_eur_m2_mediano', 'oferta_percentiles_eur_m2', 'cierre_distribucion_eur_m2'] as $key) {
        expect($sheets[$key]->estado)->toBe(IndicatorSheet::NOT_COMPUTABLE)
            ->and($sheets[$key]->valor)->toBeNull()
            ->and($sheets[$key]->motivo)->toStartWith('Muestra insuficiente: 0 de');
    }
    expect($sheets['evolucion_oficial']->estado)->toBe(IndicatorSheet::NOT_COMPUTABLE)
        ->and($sheets['evolucion_oficial']->motivo)->toBe('No hay series oficiales cargadas para este ámbito');
});

it('calcula el caso dorado con su ficha metodológica', function (): void {
    $s = (new MarketIndicators())->compute(b3m_golden(), [], b3m_date());

    expect($s['oferta_muestras']->valor)->toBe(10)
        ->and($s['oferta_precio_medio']->valor)->toBe(145000.0)
        ->and($s['oferta_precio_mediano']->valor)->toBe(145000.0)
        ->and($s['oferta_eur_m2_medio']->valor)->toBe(1450.0)
        // Percentiles tipo 7: p10 = 1.000 + 0,9·100; p25 = 1.200 + 0,25·100; p75 = 1.600 + 0,75·100; p90 = 1.800 + 0,1·100.
        ->and($s['oferta_percentiles_eur_m2']->valor)->toBe(['p10' => 1090.0, 'p25' => 1225.0, 'p50' => 1450.0, 'p75' => 1675.0, 'p90' => 1810.0])
        // Desde 1.000, anchura 200 (900 / 8 → 112,5 → 200), 5 tramos de 2 muestras.
        ->and($s['oferta_distribucion_eur_m2']->valor)->toBe([
            ['desde' => 1000.0, 'hasta' => 1200.0, 'muestras' => 2], ['desde' => 1200.0, 'hasta' => 1400.0, 'muestras' => 2],
            ['desde' => 1400.0, 'hasta' => 1600.0, 'muestras' => 2], ['desde' => 1600.0, 'hasta' => 1800.0, 'muestras' => 2],
            ['desde' => 1800.0, 'hasta' => 2000.0, 'muestras' => 2],
        ]);

    $sheet = $s['oferta_eur_m2_mediano']->toArray();
    expect($sheet)->toMatchArray([
        'clave' => 'oferta_eur_m2_mediano', 'estado' => 'calculado', 'valor' => 1450.0, 'unidad' => '€/m²', 'fecha' => '2026-12-01',
        'periodo' => '2026-11-01 a 2026-11-01', 'fuentes' => ['Inventario CLARTO'], 'muestra' => 10, 'fiabilidad' => 'media', 'tipo' => 'observado',
        'motivo' => null, 'simulado' => false,
    ])
        ->and($sheet['definicion'])->not->toBe('')
        ->and($sheet['metodologia'])->toContain('Mediana');
});

it('cuenta los duplicados una sola vez y lo anota', function (): void {
    $samples = [...b3m_golden(), b3m_offer(10, 100000, ['grupoDedup' => 'G']), b3m_offer(11, 105000, ['grupoDedup' => 'G']),
        b3m_offer(12, 150000, ['lat' => 39.46, 'lng' => -0.375, 'dormitorios' => 2]), b3m_offer(13, 150000, ['lat' => 39.4601, 'lng' => -0.375, 'dormitorios' => 2])];
    $s = (new MarketIndicators())->compute($samples, [], b3m_date());

    expect($s['oferta_muestras']->valor)->toBe(12)
        ->and($s['oferta_muestras']->notas)->toContain('2 duplicados descartados (mismo inmueble contado una sola vez)');
});

it('un anuncio retirado no cuenta como venta ni como oferta activa', function (): void {
    $samples = [...b3m_golden(), b3m_offer(20, 300000, ['activo' => false])];
    $s = (new MarketIndicators())->compute($samples, [], b3m_date());

    expect($s['oferta_muestras']->valor)->toBe(10)
        ->and($s['cierre_muestras']->valor)->toBe(0)
        ->and($s['oferta_muestras']->notas)->toContain('1 anuncios retirados fuera de la oferta activa; no se cuentan como ventas')
        ->and(fn () => new MarketSample('x', MarketSample::CLOSING, 1, b3m_date(), 'Portal'))->toThrow(InvalidArgumentException::class);

    $listing = new Listing(['estado' => 'retirado', 'precio' => 99000, 'superficie_construida' => 80, 'superficie_construida_origen' => 'anuncio',
        'retirado_en' => '2026-11-10', 'procedencia' => 'observado', 'obtenido_en' => '2026-11-11 08:00:00']);
    $listing->setAttribute('id', 5);
    $sample = MarketSample::fromListing($listing);
    expect($sample->tipo)->toBe(MarketSample::OFFER)->and($sample->activo)->toBeFalse()->and($sample->eurM2())->toBe(1237.5);
});

it('con muestra insuficiente dice «no calculable» con el motivo, nunca un número', function (): void {
    $closings = array_map(fn (int $i): MarketSample => b3m_closing($i, 150000 + $i * 1000), range(0, 3));
    $s = (new MarketIndicators())->compute($closings, [], b3m_date());

    expect($s['cierre_muestras']->valor)->toBe(4)
        ->and($s['cierre_precio_medio']->valor)->toBeNull()
        ->and($s['cierre_precio_medio']->motivo)->toBe('Muestra insuficiente: 4 de 5 necesarias')
        ->and($s['cierre_precio_medio']->fiabilidad)->toBe('insuficiente');

    $five = (new MarketIndicators())->compute([...$closings, b3m_closing(4, 154000)], [], b3m_date());
    expect($five['cierre_precio_mediano']->valor)->toBe(152000.0)
        ->and($five['cierre_precio_mediano']->fiabilidad)->toBe('baja')
        ->and($five['cierre_percentiles_eur_m2']->estado)->toBe(IndicatorSheet::NOT_COMPUTABLE);
});

it('deja fuera del €/m² las muestras sin superficie construida y lo anota', function (): void {
    $samples = [...b3m_golden(), b3m_offer(30, 500000, ['superficieConstruida' => null])];
    $s = (new MarketIndicators())->compute($samples, [], b3m_date());

    expect($s['oferta_muestras']->valor)->toBe(11)
        ->and($s['oferta_eur_m2_mediano']->muestra)->toBe(10)
        ->and($s['oferta_eur_m2_mediano']->valor)->toBe(1450.0)
        ->and($s['oferta_eur_m2_mediano']->notas)->toContain('1 muestras sin superficie construida: no entran en el €/m²');
});

it('descarta datos estimados, posteriores a la fecha o sin precio', function (): void {
    $samples = [...b3m_golden(), b3m_offer(40, 900000, ['procedencia' => Provenance::Estimado]), b3m_offer(41, 900000, ['fecha' => new DateTimeImmutable('2027-01-01')]), b3m_offer(42, 0)];
    $s = (new MarketIndicators())->compute($samples, [], b3m_date());

    expect($s['oferta_precio_medio']->valor)->toBe(145000.0)
        ->and($s['oferta_precio_medio']->notas)->toBe([
            '1 datos estimados o proyectados descartados: no son observaciones de mercado',
            '1 muestras posteriores a la fecha de cálculo descartadas',
            '1 muestras sin precio descartadas',
        ]);
});

it('da la evolución oficial interanual con su fuente, o «no calculable» con un solo periodo', function (): void {
    $points = [
        new OfficialPoint('valor_tasado_m2', 'municipio', '46250', '2026-Q3', 1620.0, 'MIVAU', '€/m²', 245),
        new OfficialPoint('valor_tasado_m2', 'municipio', '46250', '2025-Q3', 1500.0, 'MIVAU', '€/m²', 230),
        new OfficialPoint('valor_tasado_m2', 'municipio', '46250', '2026-Q2', 1580.0, 'MIVAU', '€/m²', 240),
        new OfficialPoint('ipv', 'provincia', '46', '2026-Q3', 180.5, 'INE'),
    ];
    $s = (new MarketIndicators())->compute([], $points, b3m_date());
    $mivau = $s['evolucion_oficial:valor_tasado_m2:municipio:46250:MIVAU'];

    expect($mivau->valor)->toBe(['ultimo' => 1620.0, 'periodo' => '2026-Q3', 'anterior' => 1500.0, 'periodo_anterior' => '2025-Q3', 'variacion' => 0.08, 'interanual' => true])
        ->and($mivau->tipo)->toBe(Provenance::Oficial)
        ->and($mivau->fuentes)->toBe(['MIVAU'])
        ->and($mivau->fiabilidad)->toBe('alta')
        ->and($mivau->periodo)->toBe('2025-Q3 a 2026-Q3');

    $ipv = $s['evolucion_oficial:ipv:provincia:46:INE'];
    expect($ipv->estado)->toBe(IndicatorSheet::NOT_COMPUTABLE)->and($ipv->valor)->toBeNull()->and($ipv->motivo)->toContain('un periodo');
});

it('sin periodo del año anterior compara con el periodo previo y lo dice', function (): void {
    $s = (new MarketIndicators())->compute([], [new OfficialPoint('ipv', 'provincia', '46', '2026-Q3', 110.0, 'INE'), new OfficialPoint('ipv', 'provincia', '46', '2026-Q2', 100.0, 'INE')], b3m_date());
    $ipv = $s['evolucion_oficial:ipv:provincia:46:INE'];

    expect($ipv->valor['variacion'])->toBe(0.1)->and($ipv->valor['interanual'])->toBeFalse()->and($ipv->metodologia)->toContain('periodo anterior')
        ->and($ipv->notas)->toBe(['El organismo no publica el tamaño de la muestra']);
});

it('los indicadores que necesitan un histórico de altas, retiradas y cierres responden «requiere fuente»', function (string $key): void {
    $sheet = (new MarketIndicators())->compute(b3m_golden(), [], b3m_date())[$key];

    expect($sheet->estado)->toBe(IndicatorSheet::NEEDS_SOURCE)->and($sheet->valor)->toBeNull()->and($sheet->motivo)->toStartWith('Requiere fuente');
})->with(['tiempo_comercializacion', 'meses_inventario', 'diferencia_oferta_cierre', 'ratio_ventas_altas']);

it('es reproducible aunque cambie el orden de las muestras', function (): void {
    $samples = [...b3m_golden(), b3m_offer(10, 100000, ['grupoDedup' => 'G']), b3m_offer(11, 105000, ['grupoDedup' => 'G']), b3m_closing(1, 120000)];
    $toArray = fn (array $sheets): array => array_map(fn (IndicatorSheet $s): array => $s->toArray(), $sheets);

    expect($toArray((new MarketIndicators())->compute(array_reverse($samples), [], b3m_date())))->toBe($toArray((new MarketIndicators())->compute($samples, [], b3m_date())));
});

it('marca como simulado el indicador que usa datos simulados', function (): void {
    $samples = b3m_golden();
    $samples[0] = b3m_offer(0, 100000, ['simulado' => true]);
    $s = (new MarketIndicators())->compute($samples, [], b3m_date());

    expect($s['oferta_precio_medio']->simulado)->toBeTrue()->and($s['cierre_precio_medio']->simulado)->toBeFalse();
});

it('las funciones estadísticas dan los valores de referencia', function (): void {
    expect(Statistics::median([3.0, 1.0, 2.0]))->toBe(2.0)
        ->and(Statistics::median([1.0, 2.0, 3.0, 4.0]))->toBe(2.5)
        ->and(Statistics::percentile([1.0, 2.0, 3.0, 4.0, 5.0], 25))->toBe(2.0)
        ->and(Statistics::percentileRank([1.0, 2.0, 3.0, 4.0], 2.0))->toBe(37.5)
        ->and(Statistics::weightedMean([10.0, 20.0], [1.0, 3.0]))->toBe(17.5)
        ->and(round(Statistics::weightedStdDev([10.0, 20.0], [1.0, 1.0]), 6))->toBe(5.0)
        ->and(Statistics::tukeyFences([1.0, 2.0, 3.0, 4.0, 5.0]))->toBe([-1.0, 7.0])
        ->and(round(Statistics::distanceMetres(39.46, -0.375, 39.47, -0.375)))->toBe(1112.0)
        ->and(fn () => Statistics::mean([]))->toThrow(InvalidArgumentException::class);
});
