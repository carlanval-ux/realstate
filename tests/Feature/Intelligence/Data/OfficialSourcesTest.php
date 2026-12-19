<?php

use App\Console\Commands\Intelligence\LoadOfficialIndicators;
use App\Console\Commands\TestValuations;
use App\Intelligence\Data\Contracts\CadastreSource;
use App\Intelligence\Data\Contracts\MarketIndicatorSource;
use App\Intelligence\Data\Contracts\MarketQuery;
use App\Intelligence\Data\Contracts\Observation;
use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Indicator;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\ProviderRegistry;
use App\Valuations\InHouseEstimator;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/** The observations of one source from a registry answer. @return list<Observation> */
function iiFrom(array $observations, string $source): array
{
    return array_values(array_filter($observations, fn (Observation $o): bool => $o->source === $source));
}

/** @return array<string, mixed>|null the MIVAU series of a municipality in the snapshot */
function iiMivau(string $ine): ?array
{
    return collect(InHouseEstimator::data()['ambitos'][$ine]['series'] ?? [])->firstWhere('fuente', 'mivau_tasado');
}

it('loads MIVAU by municipality and age, Registradores and the INE IPV, with period, scope and licence, idempotently', function () {
    expect(Artisan::call('clarto:inteligencia-oficiales'))->toBe(0);
    $count = Indicator::query()->count();
    $data = InHouseEstimator::data();

    $sagunto = iiMivau('46220');
    $row = fn (string $indicator, string $scope, string $code, string $period): ?Indicator => Indicator::query()
        ->where(['indicador' => $indicator, 'ambito' => $scope, 'ambito_codigo' => $code, 'periodo' => $period])->first();
    $period = LoadOfficialIndicators::period($sagunto['periodo']);
    $all = $row('valor_tasado', 'municipio', '46220', $period);
    expect($period)->toMatch('/^\d{4}-Q[1-4]$/')
        ->and($all->valor)->toBe((float) $sagunto['eur_m2'])
        ->and($all->muestra)->toBe($sagunto['muestras'])
        ->and($all->procedencia)->toBe(Provenance::Oficial)
        ->and($all->licencia)->toBe($data['fuentes']['mivau_tasado']['licencia'])
        ->and($all->source->clave)->toBe('mivau')
        ->and($all->team_id)->toBeNull()
        ->and($row('valor_tasado_hasta_5_anos', 'municipio', '46220', $period)->muestra)->toBe($sagunto['muestras_hasta_5_anos'])
        ->and($row('valor_tasado_mas_5_anos', 'municipio', '46220', $period)->valor)->toBe((float) $sagunto['mas_5_anos'])
        ->and($row('valor_tasado', 'municipio', '46250', $period)->valor)->toBe((float) iiMivau('46250')['eur_m2'])
        ->and($row('valor_tasado', 'municipio', '46131', $period)->valor)->toBe((float) iiMivau('46131')['eur_m2'])
        ->and($row('precio_compraventa', 'provincia', '46', LoadOfficialIndicators::period($data['provincias']['46']['registradores']['periodo']))->source->clave)->toBe('registradores');

    $ipv = Indicator::query()->where(['indicador' => 'ipv', 'ambito' => 'ccaa', 'ambito_codigo' => '10'])->orderBy('periodo')->get();
    expect($ipv->count())->toBe(count($data['ipv']['10']['indices']))
        ->and($ipv->last()->valor)->toBe((float) end($data['ipv']['10']['indices']))
        ->and($ipv->last()->licencia)->toContain('CC BY 4.0');

    // Licences that do not allow storing: never copied.
    expect(Indicator::query()->where('source_id', Source::key('notariado')->id)->count())->toBe(0);

    // Again: same rows, nothing new.
    Artisan::call('clarto:inteligencia-oficiales');
    expect(Indicator::query()->count())->toBe($count)
        ->and(Artisan::output())->toContain('0 nuevas, 0 actualizadas');
});

it('answers the official series of Sagunto, Gandia and València through the registry', function () {
    Artisan::call('clarto:inteligencia-oficiales');
    $registry = app(ProviderRegistry::class);

    foreach (['46220', '46131', '46250'] as $ine) {
        $result = $registry->query(MarketIndicatorSource::class, new MarketQuery(municipioIne: $ine), 1);
        $mivau = collect(iiFrom($result->observations, 'mivau'));
        $ipv = iiFrom($result->observations, 'ine');

        expect($result->used)->toContain('mivau', 'ine', 'notariado', 'registradores')
            ->and($result->missing)->toBe([])
            ->and($mivau->first(fn (Observation $o) => $o->atributos['indicador'] === 'valor_tasado' && $o->atributos['ambito'] === 'municipio')->atributos['valor'])->toBe((float) iiMivau($ine)['eur_m2'])
            ->and($mivau->contains(fn (Observation $o) => $o->atributos['ambito'] === 'provincia' && $o->atributos['ambito_codigo'] === '46'))->toBeTrue()
            ->and($ipv)->not->toBeEmpty()
            ->and(collect($ipv)->pluck('atributos.ambito_codigo')->unique()->all())->toBe(['10'])
            ->and($ipv[0]->procedencia)->toBe(Provenance::Oficial)
            ->and($ipv[0]->kind)->toBe(Observation::INDICATOR);
    }
});

it('reads Notariado only as registered by hand, and lets it price only when authorised', function () {
    $registry = app(ProviderRegistry::class);
    $query = new MarketQuery(municipioIne: '46131', codigoPostal: '46730');

    // Nothing imported yet: the series written into the snapshot, as an internal reference.
    $snapshot = iiFrom($registry->query(MarketIndicatorSource::class, $query, 1)->observations, 'notariado');
    expect($snapshot)->toHaveCount(2)
        ->and($snapshot[0]->atributos)->toMatchArray(['ambito' => 'cp', 'ambito_codigo' => '46730', 'valor' => 2125.0, 'uso' => 'referencia_interna', 'pone_precio' => false])
        ->and($snapshot[1]->atributos['ambito'])->toBe('municipio');

    // A row imported with clarto:notariado-importar wins, and with the CGN's authorisation it may price.
    DB::table('clarto_notarial_prices')->insert(['provincia' => '46', 'ine' => '46131', 'municipio' => 'Gandia', 'municipio_clave' => 'GANDIA', 'codigo_postal' => '46730',
        'tipo_vivienda' => 'todas', 'eur_m2' => 2190, 'operaciones' => 640, 'periodo' => '12 meses hasta 2026-12', 'periodo_fin' => '2026-12-31', 'origen' => 'fichero-prueba.csv', 'importado_at' => now()]);
    config(['valoraciones.notariado.autorizado' => true]);
    $imported = iiFrom($registry->query(MarketIndicatorSource::class, $query, 1)->observations, 'notariado');
    expect($imported[0]->atributos)->toMatchArray(['ambito' => 'cp', 'valor' => 2190.0, 'muestra' => 640, 'uso' => 'autorizado', 'pone_precio' => true, 'registrado_desde' => 'fichero-prueba.csv'])
        ->and($imported[0]->licencia)->not->toBeEmpty()
        ->and(Indicator::query()->count())->toBe(0);   // read, never stored
});

it('answers Catastro with the real recorded answers of Valencia, Sagunto and Gandia, and forales as not available', function () {
    Http::preventStrayRequests();
    Http::fake(fn (HttpRequest $request) => TestValuations::catastroRecording($request));
    $registry = app(ProviderRegistry::class);
    $cadastre = fn (MarketQuery $q): array => iiFrom($registry->query(CadastreSource::class, $q, 1)->observations, 'catastro');

    $valencia = $cadastre(new MarketQuery(municipioIne: '46250', direccion: 'Calle de Cuba 22, 2º 3'));
    expect($valencia)->toHaveCount(1)
        ->and($valencia[0]->atributos)->toMatchArray(['estado' => 'ok', 'referencia_catastral' => '5714102YJ2751F0005XX', 'superficie_catastral_origen' => 'catastro'])
        ->and($valencia[0]->atributos)->not->toHaveKey('superficie_util')
        ->and($valencia[0]->procedencia)->toBe(Provenance::Oficial)
        ->and($valencia[0]->licencia)->toContain('Dirección General del Catastro');

    $sagunto = $cadastre(new MarketQuery(municipioIne: '46220', direccion: 'C/ Castellón 2'));
    expect(count($sagunto))->toBeGreaterThan(1)
        ->and($sagunto[0]->atributos['estado'])->toBe('varias');

    $gandia = $cadastre(new MarketQuery(municipioIne: '46131', direccion: 'Av. República Argentina 30, 4º 17'));
    expect($gandia[0]->atributos)->toMatchArray(['estado' => 'ok', 'codigo_postal' => '46702', 'ano_construccion' => 1965])
        ->and($gandia[0]->atributos['superficie_catastral'])->toBeGreaterThan(0);

    $byReference = $cadastre(new MarketQuery(referenciaCatastral: '5714102YJ2751F0005XX'));
    expect($byReference[0]->idExterno)->toBe('5714102YJ2751F0005XX');

    $bilbao = $cadastre(new MarketQuery(municipioIne: '48020', direccion: 'Gran Vía 1'));
    expect($bilbao)->toHaveCount(1)
        ->and($bilbao[0]->atributos)->toMatchArray(['estado' => 'no_disponible', 'motivo' => 'catastro_foral']);
});

it('reports Catastro missing when it does not answer, without breaking the query', function () {
    config(['inteligencia.reintentos' => 0]);
    Http::fake(fn () => Http::failedConnection());

    $result = app(ProviderRegistry::class)->query(CadastreSource::class, new MarketQuery(referenciaCatastral: '5714102YJ2751F0005XX'), 1);
    expect($result->observations)->toBe([])
        ->and($result->missing[0]['source'])->toBe('catastro');
});
