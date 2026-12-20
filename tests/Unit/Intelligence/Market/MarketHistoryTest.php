<?php

declare(strict_types=1);

use App\Intelligence\Analytics\Market\IndicatorSheet;
use App\Intelligence\Analytics\Market\MarketIndicators;
use App\Intelligence\Analytics\Market\MarketSample;
use App\Intelligence\Data\Contracts\Provenance;

/* Histórico de mercado (#206). Casos dorados calculados a mano con datos SINTÉTICOS. Fecha de cálculo: 01/12/2026. */

const MH_KEYS = ['altas_12m', 'retiradas_12m', 'bajadas_precio_12m', 'subidas_precio_12m', 'bajada_media_precio', 'historico_oferta',
    'tiempo_comercializacion', 'dias_hasta_retirada', 'antiguedad_oferta_activa', 'meses_inventario', 'ratio_ventas_altas', 'diferencia_oferta_cierre'];

function mh_date(string $d = '2026-12-01'): DateTimeImmutable
{
    return new DateTimeImmutable($d);
}

function mh_offer(int $i, array $extra = []): MarketSample
{
    return new MarketSample(...['id' => "o{$i}", 'tipo' => MarketSample::OFFER, 'precio' => 200000.0, 'fecha' => mh_date('2026-11-01'),
        'fuente' => 'Inventario CLARTO', 'superficieConstruida' => 80.0 + 3 * $i, ...$extra]);
}

function mh_closing(int $i, float $price, ?float $asking, int $daysOnMarket): MarketSample
{
    $date = mh_date('2026-10-01')->modify("-{$i} days");

    return new MarketSample(id: "t{$i}", tipo: MarketSample::CLOSING, precio: $price, fecha: $date, fuente: 'Cierre propio',
        superficieConstruida: 120.0 + 3 * $i, evidencia: 'cierre_clarto', precioOferta: $asking, publicadoOferta: $date->modify("-{$daysOnMarket} days"));
}

/** Cinco anuncios activos publicados el 1 de febrero, abril, junio, agosto y octubre; uno retirado en marzo; cinco ventas con su anuncio. */
function mh_golden(): array
{
    $offers = [];
    foreach (['2026-02-01', '2026-04-01', '2026-06-01', '2026-08-01', '2026-10-01'] as $i => $published) {
        $offers[] = mh_offer($i + 1, ['publicadoEn' => mh_date($published)]);
    }
    $offers[] = mh_offer(6, ['publicadoEn' => mh_date('2025-06-01'), 'retiradoEn' => mh_date('2026-03-01'), 'activo' => false, 'fecha' => mh_date('2026-03-01')]);
    $closings = [mh_closing(1, 190000, 200000, 90), mh_closing(2, 194000, 200000, 120), mh_closing(3, 184000, 200000, 150),
        mh_closing(4, 200000, 200000, 60), mh_closing(5, 188000, 200000, 30)];

    return [...$offers, ...$closings];
}

it('sin datos, cada indicador del histórico es «no calculable» con su motivo y sin cifra', function (): void {
    $sheets = (new MarketIndicators())->compute([], [], mh_date());

    foreach (MH_KEYS as $key) {
        expect($sheets[$key]->estado)->toBe(IndicatorSheet::NOT_COMPUTABLE, $key)->and($sheets[$key]->valor)->toBeNull()
            ->and($sheets[$key]->motivo)->not->toBeEmpty()->and($sheets[$key]->fiabilidad)->toBe('insuficiente');
    }
    expect($sheets['diferencia_oferta_cierre']->motivo)->toBe('No hay cierres en la zona')
        ->and($sheets['bajadas_precio_12m']->motivo)->toContain('histórico de precios');
});

it('caso dorado: altas, retiradas, tiempos, inventario y diferencia oferta-cierre', function (): void {
    $s = (new MarketIndicators())->compute(mh_golden(), [], mh_date());

    // 5 altas en los 12 meses (la del anuncio retirado fue en 2025) y 1 retirada; muestra = 6 anuncios con fecha.
    expect($s['altas_12m']->valor)->toBe(5)->and($s['altas_12m']->muestra)->toBe(6)->and($s['altas_12m']->fiabilidad)->toBe('baja')
        ->and($s['retiradas_12m']->valor)->toBe(1)->and($s['retiradas_12m']->notas)->toContain('Un anuncio retirado no se cuenta como venta: las ventas son solo los cierres con prueba')
        // Días hasta la venta 90, 120, 150, 60, 30 → mediana 90.
        ->and($s['tiempo_comercializacion']->valor)->toBe(90.0)->and($s['tiempo_comercializacion']->muestra)->toBe(5)
        // Activos desde 303, 244, 183, 122 y 61 días → mediana 183.
        ->and($s['antiguedad_oferta_activa']->valor)->toBe(183.0)
        // Un solo anuncio retirado: no hay muestra.
        ->and($s['dias_hasta_retirada']->estado)->toBe(IndicatorSheet::NOT_COMPUTABLE)->and($s['dias_hasta_retirada']->motivo)->toStartWith('Muestra insuficiente: 1')
        // 5 activos ÷ (5 cierres ÷ 12) = 12 meses; estimado y como mucho fiabilidad baja.
        ->and($s['meses_inventario']->valor)->toBe(12.0)->and($s['meses_inventario']->tipo)->toBe(Provenance::Estimado)->and($s['meses_inventario']->fiabilidad)->toBe('baja')
        // 5 cierres ÷ 5 altas.
        ->and($s['ratio_ventas_altas']->valor)->toBe(1.0)->and($s['ratio_ventas_altas']->tipo)->toBe(Provenance::Estimado)
        // −5 %, −3 %, −8 %, 0 %, −6 % → mediana −5 %.
        ->and($s['diferencia_oferta_cierre']->valor)->toBe(-5.0)->and($s['diferencia_oferta_cierre']->muestra)->toBe(5)
        ->and($s['diferencia_oferta_cierre']->tipo)->toBe(Provenance::Observado);
});

it('con 4 pares oferta-cierre no da diferencia: lo dice con el tamaño de la muestra', function (): void {
    $samples = array_values(array_filter(mh_golden(), fn (MarketSample $x): bool => $x->id !== 't5'));
    $sheet = (new MarketIndicators())->compute($samples, [], mh_date())['diferencia_oferta_cierre'];

    expect($sheet->estado)->toBe(IndicatorSheet::NOT_COMPUTABLE)->and($sheet->valor)->toBeNull()
        ->and($sheet->motivo)->toBe('Muestra insuficiente: 4 pares oferta-cierre de 5 necesarios');
});

it('un cierre sin el precio de su anuncio no se compara con anuncios de otros inmuebles', function (): void {
    $closings = array_map(fn (int $i): MarketSample => mh_closing($i, 190000, null, 30), range(1, 6));
    $sheet = (new MarketIndicators())->compute([...array_slice(mh_golden(), 0, 6), ...$closings], [], mh_date())['diferencia_oferta_cierre'];

    expect($sheet->estado)->toBe(IndicatorSheet::NOT_COMPUTABLE)->and($sheet->motivo)->toBe('Ningún cierre de la zona tiene el precio anunciado del mismo inmueble');
});

it('eventos de precio y reaparición: bajadas, subidas y activos de cada mes', function (): void {
    $ev = fn (string $tipo, string $fecha, ?float $precio = null, ?float $anterior = null): array => compact('tipo', 'fecha', 'precio') + ['anterior' => $anterior];
    $offers = [
        mh_offer(1, ['eventos' => [$ev('alta', '2026-01-10', 200000), $ev('precio', '2026-03-01', 180000, 200000)]]),
        mh_offer(2, ['eventos' => [$ev('alta', '2026-02-10', 200000), $ev('precio', '2026-05-01', 190000, 200000)]]),
        mh_offer(3, ['eventos' => [$ev('alta', '2026-02-20', 200000), $ev('precio', '2026-06-01', 210000, 200000)]]),
        mh_offer(4, ['eventos' => [$ev('alta', '2026-03-10', 200000), $ev('precio', '2026-07-01', 196000, 200000)]]),
        mh_offer(5, ['eventos' => [$ev('alta', '2026-03-01', 200000), $ev('retirada', '2026-09-01'), $ev('reaparicion', '2026-10-01')]]),
    ];
    $s = (new MarketIndicators())->compute($offers, [], mh_date());
    $months = collect($s['historico_oferta']->valor['meses'])->keyBy('mes');

    expect($s['bajadas_precio_12m']->valor)->toBe(3)->and($s['subidas_precio_12m']->valor)->toBe(1)->and($s['retiradas_12m']->valor)->toBe(1)
        // −10 %, −5 %, −2 %: solo 3 bajadas, menos de 5.
        ->and($s['bajada_media_precio']->estado)->toBe(IndicatorSheet::NOT_COMPUTABLE)->and($s['bajada_media_precio']->motivo)->toBe('Muestra insuficiente: 3 bajadas de 5 necesarios')
        ->and($months)->toHaveCount(12)->and($months->keys()->first())->toBe('2026-01')->and($months->keys()->last())->toBe('2026-12')
        ->and($months['2026-03'])->toBe(['mes' => '2026-03', 'altas' => 2, 'retiradas' => 0, 'activos' => 5])
        ->and($months['2026-09']['activos'])->toBe(4)->and($months['2026-09']['retiradas'])->toBe(1)->and($months['2026-10']['activos'])->toBe(5);
});

it('es reproducible aunque cambie el orden de las muestras', function (): void {
    $samples = mh_golden();
    $a = (new MarketIndicators())->compute($samples, [], mh_date());
    $b = (new MarketIndicators())->compute(array_reverse($samples), [], mh_date());

    expect(array_map(fn (IndicatorSheet $x): array => $x->toArray(), $a))->toBe(array_map(fn (IndicatorSheet $x): array => $x->toArray(), $b));
});
