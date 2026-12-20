<?php

use App\Documents\RecordDocument;
use App\Intelligence\Analytics\Market\IndicatorSheet;
use App\Intelligence\Analytics\Market\MarketIndicators;
use App\Intelligence\Analytics\Market\MarketSample;
use App\Intelligence\Analytics\Market\OfficialPoint;
use App\Intelligence\Analytics\Valuation\Comparable;
use App\Intelligence\Analytics\Valuation\ComparablesValuation;
use App\Intelligence\Analytics\Valuation\Features;
use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Indicator;
use App\Intelligence\Data\Models\Listing;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\Models\Study;
use App\Intelligence\Data\Models\StudyItem;
use App\Intelligence\Data\Models\Transaction;
use App\Intelligence\Documents\DocumentRefused;
use App\Intelligence\Documents\StudyLink;
use App\Intelligence\Documents\StudyLinks;
use App\Intelligence\Documents\StudyPdf;
use App\Intelligence\Documents\StudyReport;
use App\Models\User;
use App\Valuations\BrandPdf;
use App\Valuations\ReportLinks;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;

/*
 * Block 5 (#195, #196, #199): documents and links of «Inteligencia inmobiliaria». Every study here is SYNTHETIC test
 * data (fictitious addresses and figures); the simulated ones are marked as such and print the simulated band.
 */

function b5Role(User $user, Team $team, string $role): User
{
    $roleId = DB::table('roles')->where('team_id', $team->id)->where('name', $role)->value('id')
        ?? DB::table('roles')->insertGetId(['team_id' => $team->id, 'name' => $role, 'guard_name' => 'web', 'created_at' => now(), 'updated_at' => now()]);
    DB::table('model_has_roles')->insertOrIgnore(['role_id' => $roleId, 'model_type' => $user->getMorphClass(), 'model_id' => $user->id, 'team_id' => $team->id]);
    $team->users()->syncWithoutDetaching([$user->id => ['role' => 'editor']]);

    return $user->fresh();
}

/** Text drawn on the PDF's pages (content streams inflated; WinAnsi bytes back to UTF-8). */
function b5Text(string $pdf): string
{
    preg_match_all('/stream\n(.*?)\nendstream/s', $pdf, $m);
    $text = '';
    foreach ($m[1] as $stream) {
        $raw = @gzuncompress($stream);
        if ($raw !== false && preg_match_all('/\((.*?)(?<!\\\\)\) Tj/s', $raw, $t)) {
            $text .= ' '.implode(' ', $t[1]);
        }
    }

    $turkish = ["\x7F" => 'ı', "\x81" => 'ğ', "\x8D" => 'Ğ', "\x8F" => 'ş', "\x90" => 'Ş', "\x9D" => 'İ'];

    return implode('', array_map(fn (string $b): string => $turkish[$b] ?? (string) mb_convert_encoding($b, 'UTF-8', 'Windows-1252'), str_split(stripslashes($text))));
}

/**
 * A validated SYNTHETIC study: a flat in Russafa (València) with six comparables (one excluded, one a registry witness of the MVI).
 * $simulated marks it as test data (the shared documents then refuse it).
 *
 * @param  array<string, mixed>  $override  result keys to replace
 */
function b5Study(Team $team, User $validator, bool $simulated, string $tipo = 'valoracion', array $override = [], ?int $propertyId = null, bool $validate = true): Study
{
    $clarto = Source::key('clarto')->id;
    $study = Study::query()->create([
        'team_id' => $team->id, 'tipo' => $tipo, 'estado' => 'para_revisar', 'titulo' => 'Piso en Russafa (DATOS SINTÉTICOS)', 'version' => 1,
        'property_id' => $propertyId, 'metodologia_version' => 'comparables-1.0.0', 'simulado' => $simulated,
        'created_by' => $validator->id,
        'resultado' => array_replace([
            'confianza' => 'media',
            'conclusion' => ['es' => 'El piso se sitúa en la franja media de Russafa: su valor de mercado estimado es de 268.000 €, con un intervalo de 252.000 € a 284.000 €.',
                'en' => 'The flat sits in the middle band of Russafa: its estimated market value is €268,000, within a €252,000–€284,000 range.'],
            'claves' => ['Cinco comparables muy próximos (menos de 450 m), cuatro de oferta y un cierre inscrito (MVI).', 'La superficie catastral (84 m²) difiere de la declarada (80 m² útiles).', 'Demanda sostenida en el barrio: el valor tasado oficial sube un 6,1 % en un año.'],
            'cifras' => ['min' => 252000, 'central' => 268000, 'max' => 284000, 'eur_m2' => 3190, 'escenarios' => ['venta_rapida' => 255000, 'mercado' => 268000, 'aspiracional' => 286000]],
            'simulador' => [['precio' => 255000, 'plazo_meses' => 2, 'probabilidad' => 0.8], ['precio' => 268000, 'plazo_meses' => 4, 'probabilidad' => 0.6], ['precio' => 286000, 'plazo_meses' => 8, 'probabilidad' => 0.3]],
            'inmueble' => [
                'direccion' => 'Calle Ficticia de Prueba 12, 3.º', 'municipio' => 'València', 'lat' => 39.4627, 'lng' => -0.3737,
                'datos' => [['campo' => 'tipologia', 'valor' => 'Piso', 'origen' => 'ficha'], ['campo' => 'dormitorios', 'valor' => 3, 'origen' => 'visita'],
                    ['campo' => 'banos', 'valor' => 1, 'origen' => 'visita'], ['campo' => 'planta', 'valor' => '3.ª', 'origen' => 'ficha'], ['campo' => 'ascensor', 'valor' => true, 'origen' => 'visita'],
                    ['campo' => 'anio_construccion', 'valor' => 1962, 'origen' => 'declarado']],
                'superficies' => ['construida' => ['valor' => 84, 'origen' => 'ficha'], 'util' => ['valor' => 80, 'origen' => 'declarado'], 'catastral' => null],
                'discrepancias' => ['La superficie útil declarada (80 m²) no se ha medido en la visita.'],
            ],
            'mercado' => [
                'ambito' => ['descripcion' => 'Russafa (Eixample, València), pisos de 2 a 4 dormitorios', 'radio_m' => 500],
                'indicadores' => [
                    ['nombre' => 'Precio medio de oferta', 'valor' => 3350, 'unidad' => '€/m²', 'procedencia' => 'observado', 'fuente' => 'clarto', 'periodo' => '2026-11', 'muestra' => 5, 'fiabilidad' => 'media', 'definicion' => 'Mediana del precio anunciado por metro cuadrado construido de los comparables incluidos'],
                    ['nombre' => 'Valor tasado medio', 'valor' => 2410, 'unidad' => '€/m²', 'procedencia' => 'oficial', 'fuente' => 'mivau', 'periodo' => '2026-T3', 'muestra' => 612, 'fiabilidad' => 'alta', 'definicion' => 'Valor tasado medio de la vivienda libre en el municipio'],
                    ['nombre' => 'Variación interanual del valor tasado', 'valor' => 6.1, 'unidad' => '%', 'procedencia' => 'oficial', 'fuente' => 'mivau', 'periodo' => '2026-T3', 'fiabilidad' => 'alta', 'definicion' => 'Cambio frente al mismo trimestre del año anterior'],
                    ['nombre' => 'Precio a 12 meses (escenario base)', 'valor' => 3420, 'unidad' => '€/m²', 'procedencia' => 'proyectado', 'fuente' => 'clarto', 'periodo' => '2027-11', 'fiabilidad' => 'baja', 'definicion' => 'Proyección del motor con la tendencia oficial'],
                ],
                'evolucion' => ['nombre' => 'Valor tasado en València', 'unidad' => '€/m²', 'fuente' => 'mivau', 'procedencia' => 'oficial',
                    'serie' => [['periodo' => '2024-T3', 'valor' => 2105], ['periodo' => '2024-T4', 'valor' => 2140], ['periodo' => '2025-T1', 'valor' => 2190], ['periodo' => '2025-T2', 'valor' => 2235],
                        ['periodo' => '2025-T3', 'valor' => 2272], ['periodo' => '2025-T4', 'valor' => 2310], ['periodo' => '2026-T1', 'valor' => 2350], ['periodo' => '2026-T2', 'valor' => 2385], ['periodo' => '2026-T3', 'valor' => 2410]]],
                'micromercados' => [['nombre' => 'Russafa', 'valor' => 3350, 'unidad' => '€/m²', 'muestra' => 5, 'fuente' => 'clarto'], ['nombre' => 'Gran Vía', 'valor' => 3980, 'unidad' => '€/m²', 'muestra' => 3, 'fuente' => 'clarto'],
                    ['nombre' => 'Arrancapins', 'valor' => 2890, 'unidad' => '€/m²', 'muestra' => 4, 'fuente' => 'clarto']],
            ],
            'metodologia' => ['descripcion' => 'Método de comparación: comparables de la zona puntuados por similitud, ajustados por planta, estado y superficie, con exclusión de atípicos y revisión del profesional. Contraste con el valor tasado oficial.',
                'limitaciones' => ['Muestra pequeña: cinco comparables.', 'Los precios de oferta no son precios de cierre.']],
        ], $override),
    ]);
    $source = fn (): array => ['source_id' => $clarto, 'procedencia' => Provenance::Observado, 'obtenido_en' => now()->subDays(3), 'simulado' => $simulated];
    $rows = [
        [3, 'Calle Sueca (ficticia)', 270000, 82, 39.4635, -0.3745, 92, [['concepto' => 'Planta', 'porcentaje' => 2], ['concepto' => 'Estado', 'porcentaje' => -3]], true, null],
        [3, 'Calle Cádiz (ficticia)', 289000, 88, 39.4618, -0.3729, 88, [['concepto' => 'Superficie', 'porcentaje' => -4]], true, null],
        [2, 'Calle Denia (ficticia)', 241000, 76, 39.4641, -0.3722, 81, [], true, null],
        [3, 'Calle Literato Azorín (ficticia)', 276000, 86, 39.4609, -0.3751, 79, ['Reforma' => -5], true, null],
        [4, 'Calle Puerto Rico (ficticia)', 410000, 96, 39.4598, -0.3712, 52, [], false, 'Atípico: ático reformado de lujo, fuera del rango de precio'],
    ];
    foreach ($rows as $i => [$rooms, $street, $price, $m2, $lat, $lng, $score, $adjustments, $included, $reason]) {
        $listing = Listing::query()->create($source() + ['team_id' => $team->id, 'id_externo' => 'sint-'.$study->id.'-'.$i, 'operacion' => 'venta', 'tipologia' => 'piso',
            'estado' => $i === 2 ? 'retirado' : 'activo', 'precio' => $price, 'superficie_construida' => $m2, 'superficie_construida_origen' => 'anuncio',
            'dormitorios' => $rooms, 'direccion' => $street, 'barrio' => 'Russafa', 'codigo_postal' => '46006', 'lat' => $lat, 'lng' => $lng, 'publicado_en' => now()->subDays(20 + 9 * $i),
            'atributos' => $i === 1 ? ['alta' => 'manual', 'fuente' => 'Lystos'] : null]);   // a comparable typed by hand from a manual search (block 4)
        StudyItem::query()->create(['study_id' => $study->id, 'listing_id' => $listing->id, 'incluido' => $included, 'motivo' => $reason, 'puntuacion' => $score, 'ajustes' => $adjustments]);
    }
    $sale = Transaction::query()->create(['procedencia' => Provenance::Oficial] + $source() + ['team_id' => $team->id, 'origen' => 'proveedor', 'evidencia' => 'registral',   // an MVI witness (block 2)
        'atributos' => ['cita' => 'MVI – Colegio de Registradores', 'fecha_consulta' => now()->subDays(3)->toDateString()], 'operacion' => 'venta', 'tipologia' => 'piso',
        'precio' => 262000, 'fecha_cierre' => now()->subMonths(2)->toDateString(), 'superficie_construida' => 83, 'superficie_construida_origen' => 'escritura',
        'codigo_postal' => '46006', 'lat' => 39.4622, 'lng' => -0.3760]);
    StudyItem::query()->create(['study_id' => $study->id, 'transaction_id' => $sale->id, 'incluido' => true, 'puntuacion' => 90, 'ajustes' => [['concepto' => 'Fecha', 'porcentaje' => 1.5]]]);

    return $validate ? b5Validate($study, $validator) : $study->refresh();
}

/** Validates a study once its comparables are in: block 4 locks a validated study and its comparables (StudyFlow::guard). */
function b5Validate(Study $study, User $validator): Study
{
    $study->forceFill(['estado' => 'validado', 'validado_por' => $validator->id, 'validado_en' => now()->subHour()])->save();

    return $study->refresh();
}

/**
 * A validated SYNTHETIC study whose figures come from the real engines of block 3 — ComparablesValuation over the
 * study's own comparables and MarketIndicators over the same samples and an official MIVAU series — through the
 * adapters StudyReport::fromValuation() and fromIndicators(). Only the professional's texts are written by hand.
 *
 * @return array{0: Study, 1: array<string, mixed>, 2: array<string, mixed>} the study, the valuation and the market part
 */
function b5EngineStudy(Team $team, User $validator, string $tipo = 'valoracion'): array
{
    $clarto = Source::key('clarto')->id;
    $today = new DateTimeImmutable('today');
    $flats = [   // planta, dormitorios, precio, m² construidos, conservación, lat, lng, días publicado, estado
        ['2', 3, 259000, 81, 'buen_estado', 39.4631, -0.3741, 18, 'activo'], ['4', 3, 289000, 88, 'reformado', 39.4618, -0.3729, 25, 'activo'],
        ['1', 2, 236000, 76, 'buen_estado', 39.4641, -0.3722, 31, 'activo'], ['3', 3, 276000, 86, 'buen_estado', 39.4609, -0.3751, 40, 'activo'],
        ['5', 3, 268000, 83, 'buen_estado', 39.4622, -0.3760, 12, 'activo'], ['2', 3, 252000, 82, 'a_reformar', 39.4636, -0.3748, 55, 'retirado'],
        ['6', 4, 412000, 97, 'reformado', 39.4598, -0.3712, 21, 'activo'],
    ];
    $listings = [];
    foreach ($flats as $i => [$floor, $rooms, $price, $m2, $state, $lat, $lng, $days, $status]) {
        $listings[] = Listing::query()->create(['team_id' => $team->id, 'source_id' => $clarto, 'id_externo' => 'motor-'.$tipo.'-'.$i, 'operacion' => 'venta', 'tipologia' => 'piso',
            'estado' => $status, 'precio' => $price, 'superficie_construida' => $m2, 'superficie_construida_origen' => 'anuncio', 'dormitorios' => $rooms, 'banos' => 1,
            'planta' => $floor, 'ascensor' => true, 'atributos' => ['conservacion' => $state, 'alta' => 'manual', 'fuente' => 'Anuncio de portal'],
            'direccion' => 'Calle Sintética '.($i + 1), 'barrio' => 'Russafa', 'codigo_postal' => '46006', 'municipio_ine' => '46250', 'lat' => $lat, 'lng' => $lng,
            'publicado_en' => $today->modify("-{$days} days")->format('Y-m-d'), 'retirado_en' => $status === 'retirado' ? $today->modify('-5 days')->format('Y-m-d') : null,
            'procedencia' => Provenance::Observado, 'obtenido_en' => now()->subDays(2), 'simulado' => false]);
    }
    $sale = Transaction::query()->create(['team_id' => $team->id, 'source_id' => $clarto, 'origen' => 'proveedor', 'evidencia' => 'registral', 'operacion' => 'venta', 'tipologia' => 'piso',
        'precio' => 262000, 'fecha_cierre' => $today->modify('-60 days')->format('Y-m-d'), 'superficie_construida' => 84, 'superficie_construida_origen' => 'escritura',
        'codigo_postal' => '46006', 'municipio_ine' => '46250', 'lat' => 39.4626, 'lng' => -0.3733, 'procedencia' => Provenance::Oficial, 'obtenido_en' => now()->subDays(2), 'simulado' => false,
        'atributos' => ['cita' => 'MVI – Colegio de Registradores', 'fecha_consulta' => $today->modify('-2 days')->format('Y-m-d'), 'conservacion' => 'buen_estado']]);

    $subject = new Features(superficieConstruida: 84.0, superficieConstruidaOrigen: 'ficha', superficieUtil: 80.0, superficieUtilOrigen: 'declarado', tipologia: 'piso',
        dormitorios: 3, banos: 1, planta: 3, ascensor: true, conservacion: 'buen_estado', anoConstruccion: 1962, lat: 39.4627, lng: -0.3737, codigoPostal: '46006', municipioIne: '46250', barrio: 'Russafa');
    $valuation = (new ComparablesValuation())->value($subject, [...array_map(fn (Listing $l): Comparable => Comparable::fromListing($l), $listings), Comparable::fromTransaction($sale)], $today)->toArray();
    $official = [];
    foreach ([['2024-T3', 2105.0], ['2024-T4', 2140.0], ['2025-T1', 2190.0], ['2025-T2', 2235.0], ['2025-T3', 2272.0], ['2025-T4', 2310.0], ['2026-T1', 2350.0], ['2026-T2', 2385.0], ['2026-T3', 2410.0]] as [$period, $v]) {
        $official[] = OfficialPoint::fromIndicator(Indicator::query()->firstOrCreate(['source_id' => Source::key('mivau')->id, 'indicador' => 'valor_tasado', 'ambito' => 'municipio', 'ambito_codigo' => '46250', 'periodo' => $period],
            ['valor' => $v, 'unidad' => '€/m²', 'muestra' => 612, 'procedencia' => Provenance::Oficial, 'obtenido_en' => now()])->load('source'));
    }
    $sheets = array_map(fn (IndicatorSheet $s): array => $s->toArray(), (new MarketIndicators())->compute([...array_map(fn (Listing $l): MarketSample => MarketSample::fromListing($l->load('source')), $listings), MarketSample::fromTransaction($sale->load('source'))], $official, $today));
    $market = StudyReport::fromIndicators($sheets, $official);

    // As block 4 stores it: StudyCalculator::run() (valoracion, indicadores) and StudyFlow::validate() (valor, a number).
    $study = Study::query()->create([
        'team_id' => $team->id, 'tipo' => $tipo, 'estado' => 'para_revisar', 'titulo' => 'Piso en Russafa (DATOS SINTÉTICOS, motor del bloque 3)', 'version' => 1,
        'metodologia_version' => ComparablesValuation::VERSION, 'simulado' => false,
        'created_by' => $validator->id,
        'definicion' => ['operacion' => 'venta', 'tipologia' => 'piso', 'ambito' => 'radio', 'municipio_ine' => '46250', 'municipio' => 'València', 'codigo_postal' => '46006',
            'barrio' => 'Russafa', 'direccion' => 'Calle Ficticia de Prueba 12, 3.º', 'zona' => ['lat' => 39.4627, 'lng' => -0.3737, 'radio_m' => 500, 'poligono' => []],
            'sujeto' => ['superficie_construida' => 84.0, 'superficie_util' => 80.0, 'dormitorios' => 3, 'banos' => 1, 'planta' => '3', 'ascensor' => true, 'ano_construccion' => 1962]],
        'resultado' => ['calculado_en' => now()->toIso8601String(), 'comparables' => ['ofertas' => 7, 'cierres' => 1, 'incluidos' => 0], 'indicadores' => $sheets]
            + ($tipo === 'valoracion' ? ['valoracion' => $valuation, 'valor' => $valuation['resultado']['valor_redondeado']] : []),
    ]);
    foreach ($valuation['comparables'] as $row) {
        [$kind, $id] = explode(':', (string) $row['id']);
        StudyItem::query()->create(['study_id' => $study->id, $kind === 'listing' ? 'listing_id' : 'transaction_id' => (int) $id, 'incluido' => $row['incluido'],
            'motivo' => $row['motivo'], 'puntuacion' => $row['similitud']['puntuacion'] ?? null, 'ajustes' => $row['ajustes']]);
    }

    return [b5Validate($study, $validator), $valuation, $market];
}

beforeEach(function () {
    Storage::fake('local');
    (require database_path('migrations/2027_02_01_000002_add_clarto_intelligence_permissions.php'))->up();
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->analyst = b5Role(User::factory()->create(['name' => 'Analista Sintético']), $this->team, 'analista');
    $this->sales = b5Role(User::factory()->create(), $this->team, 'staff');
    $this->outsider = b5Role(User::factory()->create(), $this->other, 'analista');
    (require database_path('migrations/2027_02_01_000002_add_clarto_intelligence_permissions.php'))->up();
    config(['valoraciones.enlaces.host' => 'valoraciones.clarto.test']);
});

it('draws the three documents in the four languages, with the §5.1 sections and the simulated band', function () {
    $study = b5Study($this->team, $this->analyst, simulated: true);
    foreach (['estudio_mercado', 'informe_valoracion', 'dosier_propietario'] as $document) {
        foreach (StudyReport::LOCALES as $locale) {
            $pdf = StudyPdf::render(StudyReport::from($study, $document, $locale, StudyReport::TEAM));
            $text = b5Text($pdf);
            $t = fn (string $key): string => __('inteligencia_informes.'.$key, [], $locale);

            expect($pdf)->toStartWith('%PDF-1.4')
                ->and(BrandPdf::countPages($pdf))->toBeGreaterThanOrEqual($document === 'dosier_propietario' ? 3 : 5)
                ->and($text)->toContain('ECO/805/2003')
                ->and($text)->toContain($t('simulado.banda'))
                ->and($text)->toContain($t('secciones.resumen'))
                ->and($text)->toContain($t('secciones.advertencias'))
                ->and($text)->toContain($t('secciones.mercado'));
            if ($document !== 'dosier_propietario') {
                expect($text)->toContain($t('secciones.metodologia'))->toContain('Ministerio de Vivienda y Agenda Urbana');
            }
            if ($document !== 'estudio_mercado') {
                expect($text)->toContain($t('secciones.valor'))->toContain($t('valor.aspiracional'));
            }
        }
    }
});

it('prints only figures of the study and never calls a withdrawn listing a sale', function () {
    $study = b5Study($this->team, $this->analyst, simulated: true);
    $text = b5Text(StudyPdf::render(StudyReport::from($study, 'informe_valoracion', 'es', StudyReport::TEAM)));

    expect($text)->toContain('268.000 €')->toContain('252.000 €')->toContain('284.000 €')->toContain('3.190')
        ->toContain('Oferta retirada')->toContain('Cierre')->toContain('Atípico: ático reformado')
        ->toContain('Planta +2 %; Estado –3 %')->toContain('Analista Sintético')
        ->toContain('Lystos, consulta manual')->toContain('MVI – Colegio de Registradores, consulta manual')
        ->and(substr_count($text, 'Cierre'))->toBe(1);   // the MVI witness only; the withdrawn listing is an offer
    $en = b5Text(StudyPdf::render(StudyReport::from($study, 'informe_valoracion', 'en', StudyReport::TEAM)));
    expect($en)->toContain('€268,000')->toContain('Lystos, manual search')->toContain('The flat sits in the middle band');
});

it('only documents a validated study, never shares simulated data and refuses missing figures', function () {
    $draft = b5Study($this->team, $this->analyst, simulated: false, validate: false);
    expect(fn () => StudyReport::from($draft, 'informe_valoracion', 'es'))->toThrow(DocumentRefused::class, 'Solo un estudio validado');

    $simulated = b5Study($this->team, $this->analyst, simulated: true);
    expect(fn () => StudyReport::from($simulated, 'informe_valoracion', 'es', StudyReport::THIRD_PARTY))->toThrow(DocumentRefused::class, 'datos simulados');

    $noValue = b5Study($this->team, $this->analyst, simulated: false, override: ['cifras' => null]);
    expect(fn () => StudyReport::from($noValue, 'informe_valoracion', 'es'))->toThrow(DocumentRefused::class, 'cifras.min')
        ->and(StudyReport::from($noValue, 'estudio_mercado', 'es'))->toBeInstanceOf(StudyReport::class);

    $market = b5Study($this->team, $this->analyst, simulated: false, tipo: 'mercado');
    expect(fn () => StudyReport::from($market, 'informe_valoracion', 'es'))->toThrow(DocumentRefused::class)
        ->and(fn () => StudyReport::from($market, 'informe_valoracion', 'fr'))->toThrow(DocumentRefused::class, 'Idioma no disponible');
});

it('keeps out of a third-party PDF the data whose licence does not allow it (Catastro «pendiente»)', function () {
    $study = b5Study($this->team, $this->analyst, simulated: false, override: ['inmueble' => [
        'direccion' => 'Calle Ficticia 1', 'municipio' => 'València', 'datos' => [['campo' => 'referencia_catastral', 'valor' => '0000000AA0000A0001AA', 'origen' => 'catastro']],
        'superficies' => ['catastral' => ['valor' => 84, 'origen' => 'catastro']], 'discrepancias' => [],
    ]]);

    expect(fn () => StudyReport::from($study, 'informe_valoracion', 'es', StudyReport::THIRD_PARTY))->toThrow(DocumentRefused::class, 'Catastro')
        ->and(StudyReport::from($study, 'informe_valoracion', 'es', StudyReport::TEAM))->toBeInstanceOf(StudyReport::class);

    Source::key('catastro')->forceFill(['usos' => [...Source::key('catastro')->usos, 'pdf_terceros' => 'si']])->save();
    expect(StudyReport::from($study->refresh(), 'informe_valoracion', 'es', StudyReport::THIRD_PARTY))->toBeInstanceOf(StudyReport::class);
});

it('shares only after review: link with a 128-bit code stored as a hash, archived in the property and the owner', function () {
    $property = Property::query()->create(['team_id' => $this->team->id, 'created_by' => $this->analyst->id, 'title' => 'Piso sintético', 'address' => 'Calle Ficticia 12',
        'postal_code' => '46006', 'property_type' => 'apartment', 'status' => 'available', 'deal_type' => 'sale', 'price' => 270000, 'area_sqft' => 84]);
    $owner = Party::query()->create(['team_id' => $this->team->id, 'created_by' => $this->analyst->id, 'type' => 'vendor', 'name' => 'Propietaria Sintética', 'email' => 'propietaria@example.test']);
    $study = b5Study($this->team, $this->analyst, simulated: false, propertyId: $property->id);

    $link = StudyLinks::prepare($study, 'informe_valoracion', 'va', $this->sales);
    expect($link->state())->toBe('pendiente')->and($link->code_hash)->toBeNull()
        ->and(Storage::disk('local')->exists($link->pdf_path))->toBeTrue()
        ->and(RecordDocument::query()->count())->toBe(0)
        ->and(fn () => StudyLinks::approve($link, $this->sales, reviewed: false))->toThrow(DocumentRefused::class, 'revisa')
        ->and(fn () => StudyLinks::approve($link, $this->outsider, reviewed: true))->toThrow(DocumentRefused::class, 'inteligencia.compartir');

    $shared = StudyLinks::approve($link, $this->sales, reviewed: true, partyId: $owner->id, days: 10);
    $code = substr($shared['url'], strrpos($shared['url'], '/') + 1);
    $link->refresh();
    $bytes = Storage::disk('local')->get($link->pdf_path);

    expect($shared['url'])->toStartWith('https://valoraciones.clarto.test/r/e/')
        ->and($code)->toMatch('/^'.ReportLinks::PATTERN.'$/')
        ->and(strlen(base64_decode(strtr($code, '-_', '+/').'==')))->toBe(16)
        ->and($link->code_hash)->toBe(hash('sha256', $code))
        ->and(DB::table('clarto_ii_document_links')->where('code_hash', $code)->exists())->toBeFalse()
        ->and($link->state())->toBe('activo')->and($link->revisado_por)->toBe($this->sales->id)->and($link->revisado_en)->not->toBeNull()
        ->and($link->expires_at->isSameDay(now()->addDays(10)))->toBeTrue()
        ->and($study->refresh()->estado)->toBe('compartido')
        ->and(fn () => StudyLinks::approve($link, $this->sales, reviewed: true))->toThrow(DocumentRefused::class);

    $archived = RecordDocument::query()->orderBy('id')->get();
    expect($archived)->toHaveCount(2)
        ->and($archived[0]->property_id)->toBe($property->id)->and($archived[0]->category)->toBe('informe_valoracion')
        ->and($archived[1]->party_id)->toBe($owner->id)
        ->and($archived->pluck('sha256')->unique()->all())->toBe([hash('sha256', $bytes)])
        ->and($archived[0]->path)->not->toBe($link->pdf_path)
        ->and(__('documentos.categories.informe_valoracion'))->not->toBe('documentos.categories.informe_valoracion');

    // Deleting the copy in the record never breaks the link.
    $archived[0]->delete();
    expect(Storage::disk('local')->exists($link->pdf_path))->toBeTrue();

    // Public page and PDF: same headers as /r/*, only on the valuations host, opens without previews.
    $this->withServerVariables(['REMOTE_ADDR' => '83.44.1.2']);
    $page = $this->get('https://valoraciones.clarto.test/r/e/'.$code, ['User-Agent' => 'Mozilla/5.0 (iPhone)']);
    $page->assertOk()->assertSee('Informe de valoració')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('Cache-Control', 'no-store, private')->assertHeader('X-Frame-Options', 'DENY');
    expect((string) $page->headers->get('Content-Security-Policy'))->toContain("default-src 'none'");
    $this->get('https://valoraciones.clarto.test/r/e/'.$code, ['User-Agent' => 'WhatsApp/2.23'])->assertOk();
    expect($link->refresh()->opens)->toBe(1);

    $file = $this->get('https://valoraciones.clarto.test/r/e/'.$code.'/documento.pdf');
    $file->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
    expect($file->getContent())->toBe($bytes);
    $this->get('https://panel.clarto.test/r/e/'.$code)->assertNotFound();
    $this->get('https://valoraciones.clarto.test/r/e/'.str_repeat('A', 22))->assertNotFound();

    // The free valuation's /r/{codigo} is untouched: a study code is unknown there.
    $this->get('https://valoraciones.clarto.test/r/'.$code)->assertNotFound();

    // Revoked from the panel → 410 (page and PDF).
    expect(StudyLinks::revoke($link, $this->analyst))->toBeTrue();
    $this->get('https://valoraciones.clarto.test/r/e/'.$code)->assertStatus(410);
    $this->get('https://valoraciones.clarto.test/r/e/'.$code.'/documento.pdf')->assertStatus(410);
});

it('answers 410 when the link has expired and redacts codes in logs', function () {
    $study = b5Study($this->team, $this->analyst, simulated: false, tipo: 'mercado');
    $shared = StudyLinks::approve(StudyLinks::prepare($study, 'estudio_mercado', 'tr', $this->sales), $this->sales, reviewed: true);
    $code = substr($shared['url'], strrpos($shared['url'], '/') + 1);
    $shared['link']->forceFill(['expires_at' => now()->subMinute()])->save();

    $this->get('https://valoraciones.clarto.test/r/e/'.$code)->assertStatus(410)->assertSee('süresi doldu', false);
    expect(StudyLinks::redact('ver '.$shared['url']))->toBe('ver https://valoraciones.clarto.test/r/e/'.substr($code, 0, 4).'…')
        ->and(StudyLink::query()->visibleTo($this->outsider)->count())->toBe(0)
        ->and(StudyLink::query()->visibleTo($this->sales)->count())->toBe(1);
});

it('leaves out of client documents the comparables of provenances not allowed for clients, by setting, with an internal note', function () {
    $study = b5Study($this->team, $this->analyst, simulated: false);   // comparable 2 was typed by hand from Lystos
    $team = StudyReport::from($study, 'informe_valoracion', 'es', StudyReport::TEAM);
    $client = StudyReport::from($study, 'dosier_propietario', 'es');
    expect($team->withheld)->toBe(1)->and($client->withheld)->toBe(1)
        ->and(count($client->included))->toBe(count($team->included) - 1)
        ->and(b5Text(StudyPdf::render($team)))->toContain('Lystos, consulta manual')->toContain('para documentos de cliente: 1.')
        ->and(b5Text(StudyPdf::render($client)))->not->toContain('Lystos')->not->toContain('Nota interna')
        ->and(StudyLinks::prepare($study, 'informe_valoracion', 'en', $this->sales)->comparables_retirados)->toBe(1);

    // With written permission only the setting changes; with every included comparable withheld there is nothing to share.
    config(['inteligencia.documentos.procedencias_no_cliente' => []]);
    expect(b5Text(StudyPdf::render(StudyReport::from($study, 'informe_valoracion', 'es'))))->toContain('Lystos, consulta manual');
    config(['inteligencia.documentos.procedencias_no_cliente' => ['LYSTOS', 'clarto', 'Colegio de Registradores']]);
    expect(fn () => StudyReport::from($study, 'informe_valoracion', 'es'))->toThrow(DocumentRefused::class, 'Añade comparables de otras fuentes')
        ->and(StudyReport::from($study, 'informe_valoracion', 'es', StudyReport::TEAM)->withheld)->toBe(6);
});

it('maps a comparables valuation (block 3) into the valuation part of the contract', function () {
    $valuation = ['estado' => 'calculado',
        'inmueble' => ['superficies' => ['construida' => ['m2' => 84.0, 'origen' => 'ficha'], 'util' => ['m2' => null, 'origen' => null], 'catastral' => ['m2' => 80.0, 'origen' => 'catastro']], 'discrepancias' => ['construida/catastral 5 %']],
        'resultado' => ['eur_m2' => 3190.5, 'valor_redondeado' => 268000, 'intervalo' => ['inferior' => 247000, 'superior' => 289000, 'margen' => 0.08], 'confianza' => ['nivel' => 'media', 'motivos' => []]],
        'escenarios' => ['venta_rapida' => ['precio' => 247000], 'mercado' => ['precio' => 268000], 'salida_aspiracional' => ['precio' => 281000]]];

    expect(StudyReport::fromValuation($valuation))->toBe([
        'confianza' => 'media',
        'cifras' => ['min' => 247000, 'central' => 268000, 'max' => 289000, 'eur_m2' => 3190.5, 'escenarios' => ['venta_rapida' => 247000, 'mercado' => 268000, 'aspiracional' => 281000]],
        'inmueble' => ['superficies' => ['construida' => ['valor' => 84.0, 'origen' => 'ficha'], 'util' => ['valor' => null, 'origen' => null], 'catastral' => ['valor' => 80.0, 'origen' => 'catastro']], 'discrepancias' => ['construida/catastral 5 %']],
    ])->and(StudyReport::fromValuation(['estado' => 'datos_insuficientes', 'resultado' => null]))->toBe([]);
});

it('documents the real output of the block 3 engines: valuation, comparables, adjustments and indicator sheets', function () {
    [$study, $valuation, $market] = b5EngineStudy($this->team, $this->analyst);
    expect($valuation['estado'])->toBe('calculado')
        ->and(collect($market['indicadores'])->pluck('fuente')->flatten()->unique()->sort()->values()->all())->toBe(['clarto', 'mivau'])   // found by name
        ->and($market['evolucion']['serie'])->toHaveCount(9)
        ->and(implode(' ', $market['limitaciones']))->toContain('Tiempo de comercialización (días hasta la venta): ');   // phase 2 (#206): computed or «no calculable» with its reason

    $eur = fn (mixed $v): string => number_format((float) $v, 0, ',', '.').' €';
    $client = StudyReport::from($study, 'informe_valoracion', 'es');   // licences of CLARTO and MIVAU allow third-party PDFs
    $text = b5Text(StudyPdf::render($client));
    $included = collect($valuation['comparables'])->where('incluido', true);
    $factor = collect($included->first()['ajustes']['ajustes'])->first();
    expect($text)->toContain($eur($valuation['resultado']['valor_redondeado']))->toContain($eur($valuation['resultado']['intervalo']['inferior']))
        ->toContain($eur($valuation['resultado']['intervalo']['superior']))->toContain($eur($valuation['escenarios']['salida_aspiracional']['precio']))
        ->toContain('Precio medio (precio anunciado)')->toContain('Variación interanual · Evolución oficial')->toContain('MIVAU (valor tasado)')
        ->toContain('Diferencia entre oferta y cierre: ')->toContain('MVI – Colegio de Registradores, consulta manual')->toContain('Anuncio de portal, consulta manual')
        ->toContain(__('inteligencia_informes.comparables.factores.'.$factor['factor'], [], 'es'))
        ->toContain(number_format(round($included->first()['similitud']['puntuacion']), 0, ',', '.').' %')
        ->and(count($client->included))->toBe($included->count())
        ->and($text)->toContain(__('inteligencia_informes.textos.conclusion_valoracion', ['valor' => $eur($valuation['resultado']['valor_redondeado']),
            'min' => $eur($valuation['resultado']['intervalo']['inferior']), 'max' => $eur($valuation['resultado']['intervalo']['superior'])], 'es'))
        ->toContain('Calle Ficticia de Prueba 12')->toContain('2.410');   // the subject from definicion, the official series from clarto_ii_indicators

    // resultado.valor stays the validated NUMBER (block 2 reads it) and is the figure the documents print.
    Study::withoutEvents(fn () => $study->forceFill(['resultado' => [...$study->resultado, 'valor' => 250000]])->save());   // another validated number, past the lock
    $edited = StudyReport::from($study->refresh(), 'informe_valoracion', 'en');
    expect($study->resultado['valor'])->toBe(250000)->and($edited->r['cifras']['central'])->toBe(250000)
        ->and($edited->r['cifras']['min'])->toEqual($valuation['resultado']['intervalo']['inferior'])
        ->and($edited->text($edited->r['conclusion']))->toContain('€250,000');
    foreach (StudyReport::LOCALES as $locale) {
        foreach (['estudio_mercado', 'informe_valoracion', 'dosier_propietario'] as $document) {
            expect(StudyPdf::render(StudyReport::from($study, $document, $locale)))->toStartWith('%PDF-');
        }
    }
});

it('writes the sample PDFs (synthetic data, real block 3 engines) when II_EJEMPLOS is set', function () {
    $dir = getenv('II_EJEMPLOS');
    if (! $dir) {
        $this->markTestSkipped('II_EJEMPLOS not set');
    }
    [$valuation] = b5EngineStudy($this->team, $this->analyst);
    [$market] = b5EngineStudy($this->team, $this->analyst, 'mercado');
    @mkdir($dir, 0775, true);
    foreach (StudyReport::LOCALES as $locale) {
        foreach ([[$market, 'estudio_mercado'], [$valuation, 'informe_valoracion'], [$valuation, 'dosier_propietario']] as [$study, $document]) {
            $report = StudyReport::from($study, $document, $locale, StudyReport::TEAM);
            file_put_contents($dir.'/'.str_replace('.pdf', '-SINTETICO.pdf', StudyPdf::filename($report)), StudyPdf::render($report));
        }
    }
    expect(count(glob($dir.'/*.pdf')))->toBeGreaterThanOrEqual(12);
});
