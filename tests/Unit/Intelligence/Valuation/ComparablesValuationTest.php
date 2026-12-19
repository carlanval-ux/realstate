<?php

declare(strict_types=1);

use App\Intelligence\Analytics\Valuation\Comparable;
use App\Intelligence\Analytics\Valuation\ComparablesValuation;
use App\Intelligence\Analytics\Valuation\Features;
use App\Intelligence\Analytics\Valuation\ManualDecision;
use App\Intelligence\Analytics\Valuation\PriceSimulator;
use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Transaction;

/*
 * Casos dorados calculados a mano. Datos SINTÉTICOS de prueba, no de mercado.
 * Inmueble tipo: piso de 100 m² construidos (ficha) y 100 catastrales, 3 dormitorios, 2 baños, 2.ª planta con
 * ascensor, buen estado, 1990, exterior, sin terraza, garaje ni trastero. Fecha de valoración: 01/12/2026.
 * Un comparable «gemelo» (mismas características, mismo punto, de hace un mes) puntúa 100 y no lleva ajustes.
 */

function b3_subject(array $override = []): Features
{
    return new Features(...[
        'superficieConstruida' => 100.0, 'superficieConstruidaOrigen' => 'ficha',
        'superficieCatastral' => 100.0, 'superficieCatastralOrigen' => 'catastro',
        'tipologia' => 'piso', 'dormitorios' => 3, 'banos' => 2, 'planta' => 2, 'ascensor' => true, 'exterior' => true,
        'conservacion' => 'buen_estado', 'anoConstruccion' => 1990, 'terrazaM2' => 0.0, 'garaje' => false, 'trastero' => false,
        'lat' => 39.4600, 'lng' => -0.3750, 'codigoPostal' => '46006', ...$override,
    ]);
}

function b3_twin(string $id, float $price, array $features = [], array $extra = []): Comparable
{
    return new Comparable(...[
        'id' => $id, 'tipo' => Comparable::CLOSING, 'precio' => $price, 'fecha' => new DateTimeImmutable('2026-11-01'),
        'caracteristicas' => b3_subject($features), 'fuente' => 'Prueba sintética', 'evidencia' => 'notarial', ...$extra,
    ]);
}

function b3_date(): DateTimeImmutable
{
    return new DateTimeImmutable('2026-12-01');
}

/** Cinco cierres gemelos a 1.800, 1.900, 2.000, 2.100 y 2.200 €/m². */
function b3_golden(): array
{
    return array_map(fn (int $i): Comparable => b3_twin("c{$i}", 180000 + $i * 10000), range(0, 4));
}

it('valora el caso dorado con su intervalo, confianza y tres escenarios', function (): void {
    $r = (new ComparablesValuation())->value(b3_subject(), b3_golden(), b3_date())->toArray();

    expect($r['estado'])->toBe('calculado')
        ->and($r['procedencia'])->toBe('estimado')
        ->and($r['inmueble']['superficie_usada'])->toBe(['tipo' => 'construida', 'm2' => 100.0, 'origen' => 'ficha'])
        ->and($r['resultado']['eur_m2'])->toBe(2000.0)
        ->and($r['resultado']['valor_redondeado'])->toBe(200000.0)
        // Desviación típica 141,42 → CV 7,07 %; 5 comparables → «media» (alta pide 6); margen = máx(8 %, 7,07 %).
        ->and($r['resultado']['confianza']['nivel'])->toBe('media')
        ->and($r['resultado']['confianza']['coeficiente_variacion'])->toBe(0.0707)
        ->and($r['resultado']['confianza']['similitud_media'])->toBe(100.0)
        ->and($r['resultado']['intervalo'])->toMatchArray(['inferior' => 184000.0, 'superior' => 216000.0, 'margen' => 0.08])
        ->and($r['escenarios']['venta_rapida']['precio'])->toBe(184000.0)
        ->and($r['escenarios']['mercado']['precio'])->toBe(200000.0)
        // 200.000 ÷ 0,90 = 222.222 → 222.000.
        ->and($r['escenarios']['salida_aspiracional']['precio'])->toBe(222000.0)
        ->and($r['escenarios']['salida_aspiracional']['eur_m2'])->toBe(2220.0)
        // Q1 1.900, Q3 2.100, RIC 200 → límites [1.600, 2.400]: ninguno fuera.
        ->and($r['atipicos']['limites'])->toBe([1600.0, 2400.0])
        ->and($r['resumen'])->toBe(['total' => 5, 'incluidos' => 5, 'excluidos' => []]);

    foreach ($r['comparables'] as $c) {
        expect($c['similitud']['puntuacion'])->toBe(100.0)->and($c['ajustes']['ajustes'])->toBe([])->and($c['peso'])->toBe(1.0);
    }
});

it('con seis gemelos poco dispersos da confianza alta', function (): void {
    $comparables = array_map(fn (int $i): Comparable => b3_twin("c{$i}", 195000 + $i * 2000), range(0, 5));
    $r = (new ComparablesValuation())->value(b3_subject(), $comparables, b3_date())->toArray();

    expect($r['resultado']['confianza']['nivel'])->toBe('alta')
        ->and($r['resultado']['intervalo']['margen'])->toBe(0.05);
});

it('sin comparables dice «datos insuficientes», no da cifra y ofrece el contraste oficial', function (): void {
    $contraste = ['valor' => 190000.0, 'fuente' => 'Estimador CLARTO (MIVAU)', 'metodo' => 'InHouseEstimator 2.0.0'];
    $r = (new ComparablesValuation())->value(b3_subject(), [], b3_date(), [], $contraste)->toArray();

    expect($r['estado'])->toBe('datos_insuficientes')
        ->and($r['resultado'])->toBeNull()
        ->and($r['escenarios'])->toBeNull()
        ->and($r['motivo'])->toContain('0 comparables válidos')->toContain('contraste oficial')
        ->and($r['contraste_oficial']['valor'])->toBe(190000.0);
});

it('con un solo comparable no da cifra', function (): void {
    $result = (new ComparablesValuation())->value(b3_subject(), [b3_twin('c1', 200000)], b3_date());

    expect($result->sufficient())->toBeFalse()
        ->and($result->value())->toBeNull()
        ->and($result->toArray()['resumen']['incluidos'])->toBe(1)
        ->and(fn () => (new PriceSimulator())->position($result, 200000))->toThrow(InvalidArgumentException::class);
});

it('con dos comparables tampoco: hacen falta tres', function (): void {
    $r = (new ComparablesValuation())->value(b3_subject(), [b3_twin('c1', 200000), b3_twin('c2', 210000)], b3_date())->toArray();

    expect($r['estado'])->toBe('datos_insuficientes')->and($r['motivo'])->toContain('2 comparables válidos');
});

it('compara con el contraste oficial cuando hay cifra', function (): void {
    $r = (new ComparablesValuation())->value(b3_subject(), b3_golden(), b3_date(), [], ['valor' => 160000.0, 'fuente' => 'MIVAU'])->toArray();

    expect($r['contraste_oficial']['diferencia'])->toBe(0.25);
});

it('descarta duplicados: mismo grupo, misma referencia catastral o mismo inmueble a pocos metros', function (): void {
    $comparables = [
        ...b3_golden(),
        // Misma vivienda anunciada antes de venderse (c0 es el cierre): se queda el cierre.
        new Comparable('oferta-c0', Comparable::OFFER, 195000, new DateTimeImmutable('2026-09-01'), b3_subject(), 'Portal', grupoDedup: 'G1'),
        b3_twin('c9', 240000, ['referenciaCatastral' => '1234567YJ2713S0001AB'], ['grupoDedup' => null]),
        b3_twin('c10', 241000, ['referenciaCatastral' => '1234567YJ2713S0001AB']),
        // Mismo precio, superficie y dormitorios que c2 a unos 10 m.
        b3_twin('c2-bis', 200000, ['lat' => 39.46009]),
    ];
    $comparables[0] = b3_twin('c0', 180000, [], ['grupoDedup' => 'G1']);
    $r = (new ComparablesValuation())->value(b3_subject(), $comparables, b3_date())->toArray();
    $by = array_column($r['comparables'], null, 'id');

    expect($by['oferta-c0']['codigo'])->toBe('duplicado')
        ->and($by['oferta-c0']['motivo'])->toContain('c0')->toContain('grupo de deduplicación')
        ->and($by['c9']['codigo'])->toBe('duplicado')   // más antiguo por id a igual fecha y tipo: se queda c10
        ->and($by['c9']['motivo'])->toContain('referencia catastral')
        ->and($by['c10']['incluido'])->toBeTrue()
        ->and($by['c2-bis']['codigo'])->toBe('duplicado')
        ->and($by['c2']['incluido'])->toBeTrue()
        ->and($r['resumen']['excluidos']['duplicado'])->toBe(3);
});

it('excluye un atípico con la regla de Tukey y lo explica', function (): void {
    // €/m²: 1.900, 1.950, 2.000, 2.050, 2.100 y 4.000. Q1 1.962,5; Q3 2.087,5; RIC 125 → límites [1.775, 2.275].
    $comparables = [...array_map(fn (int $i): Comparable => b3_twin("c{$i}", 190000 + $i * 5000), range(0, 4)), b3_twin('caro', 400000)];
    $r = (new ComparablesValuation())->value(b3_subject(), $comparables, b3_date())->toArray();
    $caro = array_column($r['comparables'], null, 'id')['caro'];

    expect($caro['incluido'])->toBeFalse()
        ->and($caro['codigo'])->toBe('atipico')
        ->and($caro['motivo'])->toContain('4.000')->toContain('[1.775, 2.275]')->toContain('Tukey')
        ->and($r['atipicos']['limites'])->toBe([1775.0, 2275.0])
        ->and($r['resultado']['eur_m2'])->toBe(2000.0);
});

it('con 3 o 4 comparables no excluye atípicos: marca para revisar el que se aleja más de un 25 % de la mediana', function (): void {
    // €/m²: 1.900, 2.000 y 4.000; mediana 2.000 → «c» se aleja un 100 %, «a» un 5 %.
    $r = (new ComparablesValuation())->value(b3_subject(), [b3_twin('a', 190000), b3_twin('b', 200000), b3_twin('c', 400000)], b3_date())->toArray();
    $by = array_column($r['comparables'], null, 'id');

    expect($r['atipicos']['limites'])->toBeNull()
        ->and($r['resumen']['incluidos'])->toBe(3)
        ->and($by['c']['incluido'])->toBeTrue()
        ->and($by['c']['revisar'])->toBe('Su €/m² ajustado (4.000) se aleja un 100,0 % de la mediana (2.000): confirma que es comparable o exclúyelo a mano')
        ->and($by['a']['revisar'])->toBeNull()
        ->and($by['b']['revisar'])->toBeNull()
        ->and($r['avisos'])->toContain('Con menos de 5 comparables no se aplica la regla de atípicos: se marca para revisar el que se aleja más de un 25 % de la mediana')
        ->and($r['avisos'])->toContain('Revisa c: su €/m² ajustado (4.000) se aleja un 100,0 % de la mediana (2.000): confirma que es comparable o exclúyelo a mano')
        ->and($r['avisos'])->toContain('Muestra pequeña: 3 comparables. La cifra es orientativa; con 6 o más, parecidos y poco dispersos, la confianza puede ser alta')
        ->and($r['resultado']['confianza']['nivel'])->toBe('baja');

    // Con 3 gemelos casi iguales la confianza sigue siendo baja: 3 no bastan.
    $tight = (new ComparablesValuation())->value(b3_subject(), [b3_twin('a', 199000), b3_twin('b', 200000), b3_twin('c', 201000)], b3_date())->toArray();
    expect($tight['resultado']['confianza']['nivel'])->toBe('baja')->and($tight['resultado']['intervalo']['margen'])->toBe(0.12);
});

it('sin muestra pequeña ni pocos datos no avisa de ninguna de las dos', function (): void {
    $comparables = array_map(fn (int $i): Comparable => b3_twin("c{$i}", 195000 + $i * 2000), range(0, 5));
    $avisos = implode(' | ', (new ComparablesValuation())->value(b3_subject(), $comparables, b3_date())->toArray()['avisos']);

    expect($avisos)->not->toContain('Muestra pequeña')->not->toContain('pocos datos');
});

it('puntúa la ubicación de un comparable manual sin coordenadas por barrio, código postal o municipio', function (): void {
    $here = ['lat' => null, 'lng' => null, 'barrio' => 'Russafa', 'codigoPostal' => '46006', 'municipioIne' => '46250'];
    $subject = b3_subject($here);
    $cases = [
        'barrio' => [[...$here, 'barrio' => 'russafa '], 0.7],
        'cp' => [[...$here, 'barrio' => 'Gran Vía'], 0.6],
        'municipio' => [[...$here, 'barrio' => null, 'codigoPostal' => '46010'], 0.4],
        'otra' => [[...$here, 'barrio' => null, 'codigoPostal' => '46500', 'municipioIne' => '46220'], 0.2],
        'nada' => [['lat' => null, 'lng' => null, 'codigoPostal' => null], 0.5],
    ];
    $comparables = array_map(fn (string $id): Comparable => b3_twin($id, 200000, $cases[$id][0]), array_keys($cases));
    $by = array_column((new ComparablesValuation())->value($subject, $comparables, b3_date())->toArray()['comparables'], null, 'id');

    foreach ($cases as $id => [, $closeness]) {
        expect($by[$id]['similitud']['componentes']['distancia']['cercania'])->toBe($closeness);
    }
    expect($by['nada']['similitud']['componentes']['distancia']['nota'])->toBe('sin dato de ubicación')
        ->and($by['nada']['similitud']['datos'])->toBe(8)
        ->and($by['barrio']['similitud']['datos'])->toBe(9);
});

it('con comparables manuales de pocos datos avisa y no da confianza alta', function (): void {
    // Lo típico de un comparable apuntado a mano: precio, superficie, fecha y código postal.
    $thin = fn (string $id, float $price): Comparable => new Comparable($id, Comparable::OFFER, $price, new DateTimeImmutable('2026-11-15'),
        new Features(superficieConstruida: 100.0, superficieConstruidaOrigen: 'anuncio', codigoPostal: '46006'), 'Lystos (apuntado a mano)');
    $comparables = array_map(fn (int $i): Comparable => $thin("m{$i}", 220000 + $i * 1000), range(0, 6));
    $r = (new ComparablesValuation())->value(b3_subject(), $comparables, b3_date())->toArray();
    $first = $r['comparables'][0]['similitud'];

    // Datos conocidos: ubicación (CP), superficie y fecha = 3 de 9; el resto, neutro (0,5).
    expect($first['datos'])->toBe(3)
        ->and($r['estado'])->toBe('calculado')
        ->and($r['resultado']['confianza']['datos_medios'])->toBe(3.0)
        ->and($r['resultado']['confianza']['nivel'])->not->toBe('alta')
        ->and($r['resultado']['confianza']['motivos'])->toContain('3,0 de 9 características conocidas de media')
        ->and(implode(' | ', $r['avisos']))->toContain('Los comparables tienen pocos datos (de media 3,0 de 9 características conocidas)');
});

it('permite incluir a mano un atípico y excluir otro, siempre con motivo y usuario', function (): void {
    $comparables = [...array_map(fn (int $i): Comparable => b3_twin("c{$i}", 190000 + $i * 5000), range(0, 4)), b3_twin('caro', 400000)];
    $decisions = [new ManualDecision('caro', true, 'Misma finca, vistas al mar', 7), new ManualDecision('c0', false, 'Venta entre familiares', 7)];
    $r = (new ComparablesValuation())->value(b3_subject(), $comparables, b3_date(), $decisions)->toArray();
    $by = array_column($r['comparables'], null, 'id');

    expect($by['caro']['incluido'])->toBeTrue()
        ->and($by['caro']['manual'])->toBe(['comparable' => 'caro', 'incluir' => true, 'motivo' => 'Misma finca, vistas al mar', 'usuario' => 7])
        ->and($by['c0']['codigo'])->toBe('exclusion_manual')
        ->and($by['c0']['motivo'])->toContain('Venta entre familiares')
        // 1.950 + 2.000 + 2.050 + 2.100 + 4.000 = 12.100 / 5 = 2.420 €/m².
        ->and($r['resultado']['eur_m2'])->toBe(2420.0);

    expect(fn () => new ManualDecision('c1', false, '  ', 7))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ManualDecision('c1', false, 'motivo', ''))->toThrow(InvalidArgumentException::class)
        ->and(fn () => (new ComparablesValuation())->value(b3_subject(), $comparables, b3_date(), [new ManualDecision('no-existe', false, 'x', 1)]))->toThrow(InvalidArgumentException::class);
});

it('una inclusión manual no salta las reglas firmes (duplicado, sin precio)', function (): void {
    $comparables = [...b3_golden(), b3_twin('dup', 200000, ['lat' => 39.46001]), new Comparable('sin-precio', Comparable::OFFER, null, new DateTimeImmutable('2026-11-01'), b3_subject(), 'Portal')];
    $r = (new ComparablesValuation())->value(b3_subject(), $comparables, b3_date(), [new ManualDecision('dup', true, 'Quiero', 1), new ManualDecision('sin-precio', true, 'Quiero', 1)])->toArray();
    $by = array_column($r['comparables'], null, 'id');

    expect($by['dup']['codigo'])->toBe('duplicado')
        ->and($by['dup']['motivo'])->toContain('no se puede incluir a mano')
        ->and($by['sin-precio']['incluido'])->toBeFalse()
        ->and($by['sin-precio']['motivo'])->toContain('no se puede incluir a mano')
        ->and($r['resumen']['incluidos'])->toBe(5);
});

it('ajusta cada diferencia con su factor y su motivo, y una oferta pasa a precio de cierre', function (): void {
    // Oferta en 4.ª sin ascensor: −10 % − 3 % = −13 % frente al 0 % del inmueble → +13 %; negociación −10 % → +3 %.
    $offer = new Comparable('o1', Comparable::OFFER, 150000, new DateTimeImmutable('2026-11-01'), b3_subject(['planta' => 4, 'ascensor' => false]), 'Portal');
    $r = (new ComparablesValuation())->value(b3_subject(), [...b3_golden(), $offer], b3_date())->toArray();
    $o = array_column($r['comparables'], null, 'id')['o1'];

    expect($o['eur_m2'])->toBe(1500.0)
        ->and($o['ajustes']['ajustes'])->toBe([
            ['factor' => 'planta_ascensor', 'valor' => 0.13, 'motivo' => 'Inmueble: planta 2 con ascensor (0,0 %); comparable: planta 4 sin ascensor (−13,0 %)'],
            ['factor' => 'negociacion', 'valor' => -0.1, 'motivo' => 'Precio de oferta → precio de cierre (hipótesis −10,0 %, sin cierres propios para calibrarla)'],
        ])
        ->and($o['ajustes']['total'])->toBe(0.03)
        ->and($o['eur_m2_ajustado'])->toBe(1545.0);
});

it('no ajusta lo que no se sabe y lo deja dicho', function (): void {
    $c = b3_twin('c', 200000, ['conservacion' => null, 'garaje' => null]);
    $r = (new ComparablesValuation())->value(b3_subject(), [$c, ...array_slice(b3_golden(), 0, 2)], b3_date())->toArray();
    $row = array_column($r['comparables'], null, 'id')['c'];

    expect($row['ajustes']['ajustes'])->toBe([])
        ->and($row['ajustes']['sin_ajuste'])->toBe(['conservacion: sin dato en el comparable', 'garaje: sin dato en el comparable'])
        ->and($row['similitud']['componentes']['conservacion']['cercania'])->toBe(0.5);
});

it('excluye por similitud baja, ajuste excesivo, otra tipología, alquiler, fecha posterior o dato no observado', function (): void {
    $comparables = [
        ...b3_golden(),
        b3_twin('lejos', 200000, ['lat' => 39.50, 'lng' => -0.30, 'dormitorios' => 1, 'banos' => 1, 'planta' => 7, 'ascensor' => false, 'conservacion' => 'obra_nueva', 'anoConstruccion' => 2020, 'exterior' => false, 'garaje' => true, 'superficieConstruida' => 55.0]),
        b3_twin('reformar', 150000, ['conservacion' => 'a_reformar', 'planta' => 0, 'anoConstruccion' => 1950, 'exterior' => false]),
        b3_twin('casa', 300000, ['tipologia' => 'chalet']),
        b3_twin('alquiler', 900, [], ['operacion' => 'alquiler']),
        b3_twin('futuro', 200000, [], ['fecha' => new DateTimeImmutable('2026-12-15')]),
        new Comparable('avm', Comparable::OFFER, 200000, new DateTimeImmutable('2026-11-01'), b3_subject(), 'AVM', Provenance::Estimado),
    ];
    $by = array_column((new ComparablesValuation())->value(b3_subject(), $comparables, b3_date())->toArray()['comparables'], 'codigo', 'id');

    expect($by)->toMatchArray([
        'lejos' => 'poca_similitud', 'reformar' => 'ajuste_excesivo', 'casa' => 'otra_tipologia', 'alquiler' => 'operacion',
        'futuro' => 'fecha_posterior', 'avm' => 'no_es_dato_de_mercado',
    ]);
});

it('gestiona discrepancias de superficie: avisa, baja la confianza, ensancha el intervalo y pesa menos el comparable', function (): void {
    // Inmueble: 120 m² declarados frente a 100 catastrales (20 % > 15 %).
    $subject = b3_subject(['superficieConstruida' => 120.0, 'superficieConstruidaOrigen' => 'declarado']);
    $comparables = array_map(fn (int $i): Comparable => b3_twin("c{$i}", (195000 + $i * 2000) * 1.2, ['superficieConstruida' => 120.0, 'superficieCatastral' => 120.0]), range(0, 5));
    $comparables[5] = b3_twin('c5', 245000, ['superficieConstruida' => 120.0, 'superficieCatastral' => 120.0, 'superficieUtil' => 130.0, 'superficieUtilOrigen' => 'anuncio']);
    $r = (new ComparablesValuation())->value($subject, $comparables, b3_date())->toArray();

    expect($r['inmueble']['discrepancias'][0])->toContain('difiere un 20,0 %')
        ->and($r['avisos'][0])->toContain('difiere')
        ->and($r['inmueble']['superficies']['catastral'])->toBe(['m2' => 100.0, 'origen' => 'catastro'])
        ->and($r['inmueble']['superficies']['util'])->toBe(['m2' => null, 'origen' => null])
        ->and($r['resultado']['confianza']['nivel'])->toBe('media')   // sería alta sin la discrepancia
        ->and($r['resultado']['confianza']['motivos'])->toContain('las superficies del inmueble no cuadran: baja un nivel')
        ->and($r['resultado']['intervalo']['margen'])->toBe(0.13);   // 8 % de «media» + 5 puntos

    $c5 = array_column($r['comparables'], null, 'id')['c5'];
    expect($c5['discrepancias'][0])->toContain('útil (130 m²) es mayor que la construida (120 m²)')
        ->and($c5['peso'])->toBe(0.5);
});

it('nunca mezcla superficies: sin la construida del inmueble usa la útil, y sin ella la catastral con aviso', function (): void {
    $useful = b3_subject(['superficieConstruida' => null, 'superficieConstruidaOrigen' => null, 'superficieUtil' => 85.0, 'superficieUtilOrigen' => 'visita']);
    $r = (new ComparablesValuation())->value($useful, b3_golden(), b3_date())->toArray();
    expect($r['inmueble']['superficie_usada']['tipo'])->toBe('util')
        ->and(array_unique(array_column($r['comparables'], 'codigo')))->toBe(['sin_superficie']);

    $cadastral = b3_subject(['superficieConstruida' => null, 'superficieConstruidaOrigen' => null]);
    $r = (new ComparablesValuation())->value($cadastral, b3_golden(), b3_date())->toArray();
    expect($r['inmueble']['superficie_usada'])->toBe(['tipo' => 'catastral', 'm2' => 100.0, 'origen' => 'catastro'])
        ->and($r['estado'])->toBe('calculado')
        ->and($r['avisos'])->toContain('El €/m² se calcula sobre la superficie catastral: no es la útil ni está verificada');
});

it('es reproducible: mismo resultado y huella aunque cambie el orden; otra entrada, otra huella', function (): void {
    $comparables = [...b3_golden(), new Comparable('o1', Comparable::OFFER, 150000, new DateTimeImmutable('2026-10-01'), b3_subject(['planta' => 4, 'ascensor' => false]), 'Portal')];
    $decisions = [new ManualDecision('c0', false, 'Venta entre familiares', 3), new ManualDecision('c1', false, 'Mal anotado', 3)];
    $engine = new ComparablesValuation();
    $a = $engine->value(b3_subject(), $comparables, b3_date(), $decisions)->toArray();
    $b = $engine->value(b3_subject(), array_reverse($comparables), b3_date(), array_reverse($decisions))->toArray();
    $c = $engine->value(b3_subject(), $comparables, new DateTimeImmutable('2026-12-02'), $decisions)->toArray();

    expect($b)->toBe($a)
        ->and($a['huella'])->toMatch('/^[0-9a-f]{64}$/')
        ->and($c['huella'])->not->toBe($a['huella']);
});

it('no usa nunca la palabra «tasación» ni da probabilidades de venta', function (): void {
    $json = json_encode((new ComparablesValuation())->value(b3_subject(), b3_golden(), b3_date())->toArray(), JSON_UNESCAPED_UNICODE);

    expect(mb_strtolower($json))->not->toContain('tasaci')->not->toContain('probabilidad');
});

it('marca el resultado como simulado si entra un dato simulado', function (): void {
    $comparables = b3_golden();
    $comparables[0] = b3_twin('c0', 180000, [], ['simulado' => true]);
    $r = (new ComparablesValuation())->value(b3_subject(), $comparables, b3_date())->toArray();

    expect($r['simulado'])->toBeTrue()->and($r['avisos'])->toContain('Incluye datos simulados: no se puede entregar a terceros');
});

it('avisa si el inmueble está ocupado o si todos los testigos son ofertas', function (): void {
    $offers = array_map(fn (int $i): Comparable => new Comparable("o{$i}", Comparable::OFFER, 200000 + $i * 1000, new DateTimeImmutable('2026-11-01'), b3_subject(['lat' => 39.46 + $i / 1000]), 'Portal'), range(0, 2));
    $r = (new ComparablesValuation())->value(b3_subject(['ocupacion' => 'ocupado']), $offers, b3_date())->toArray();

    expect(implode(' | ', $r['avisos']))->toContain('está ocupado')->toContain('Todos los comparables son ofertas');
});

it('simula la posición de un precio frente a los comparables', function (): void {
    $result = (new ComparablesValuation())->value(b3_subject(), b3_golden(), b3_date());
    $sim = new PriceSimulator();

    expect($sim->position($result, 200000))->toMatchArray([
        'eur_m2' => 2000.0, 'percentil_cierre' => 50.0, 'percentil_oferta' => null, 'diferencia_mercado' => 0.0,
        'comparables_mas_baratos' => 2, 'comparables_mas_caros' => 2, 'zona' => 'mercado',
    ])
        ->and($sim->position($result, 190000)['zona'])->toBe('venta_rapida')
        ->and($sim->position($result, 180000)['zona'])->toBe('por_debajo')
        ->and($sim->position($result, 220000)['zona'])->toBe('aspiracional')
        ->and($sim->position($result, 230000)['zona'])->toBe('por_encima')
        ->and($sim->position($result, 230000)['percentil_cierre'])->toBe(100.0)
        ->and($sim->position($result, 230000)['diferencia_mercado'])->toBe(0.15)
        ->and(fn () => $sim->position($result, 0))->toThrow(InvalidArgumentException::class);
});

it('un cierre necesita prueba: un anuncio retirado sigue siendo una oferta', function (): void {
    expect(fn () => new Comparable('x', Comparable::CLOSING, 1, new DateTimeImmutable(), b3_subject(), 'Portal'))->toThrow(InvalidArgumentException::class);

    $listing = new Listing([
        'estado' => 'retirado', 'precio' => 210000, 'operacion' => 'venta', 'tipologia' => 'piso', 'planta' => 'bajo', 'ascensor' => true,
        'superficie_construida' => 95, 'superficie_construida_origen' => 'anuncio', 'superficie_catastral' => 90, 'superficie_catastral_origen' => 'catastro',
        'dormitorios' => 3, 'banos' => 1, 'retirado_en' => '2026-10-15', 'procedencia' => 'observado', 'obtenido_en' => '2026-10-16 10:00:00',
        'atributos' => ['conservacion' => 'reformado', 'ano_construccion' => 1975, 'garaje' => true, 'ocupacion' => 'libre'],
    ]);
    $listing->setAttribute('id', 12);
    $c = Comparable::fromListing($listing);

    expect($c->id)->toBe('listing:12')
        ->and($c->tipo)->toBe(Comparable::OFFER)
        ->and($c->fecha->format('Y-m-d'))->toBe('2026-10-15')
        ->and($c->caracteristicas->planta)->toBe(0)
        ->and($c->caracteristicas->superficieUtil)->toBeNull()
        ->and($c->caracteristicas->superficieCatastral)->toBe(90.0)
        ->and($c->caracteristicas->conservacion)->toBe('reformado')
        ->and($c->caracteristicas->garaje)->toBeTrue();

    $transaction = new Transaction(['origen' => 'clarto', 'evidencia' => 'escritura', 'precio' => 200000, 'fecha_cierre' => '2026-11-20',
        'superficie_construida' => 95, 'superficie_construida_origen' => 'escritura', 'procedencia' => 'observado', 'obtenido_en' => '2026-11-21 09:00:00']);
    $transaction->setAttribute('id', 4);
    $t = Comparable::fromTransaction($transaction);

    expect($t->tipo)->toBe(Comparable::CLOSING)->and($t->evidencia)->toBe('escritura')->and($t->id)->toBe('transaction:4');
});

it('lee la planta de los textos habituales', function (string|int|null $raw, ?int $floor): void {
    expect(Features::floor($raw))->toBe($floor);
})->with([['3', 3], [4, 4], ['-1', -1], ['Bajo', 0], ['entresuelo', 0], ['ático', null], [null, null]]);
