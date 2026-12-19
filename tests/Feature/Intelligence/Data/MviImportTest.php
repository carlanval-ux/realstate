<?php

use App\Intelligence\Data\Contracts\ClosedTransactionSource;
use App\Intelligence\Data\Contracts\MarketQuery;
use App\Intelligence\Data\Contracts\Observation;
use App\Intelligence\Data\Contracts\Provenance;
use App\Intelligence\Data\Models\Source;
use App\Intelligence\Data\Models\Transaction;
use App\Intelligence\Data\ProviderRegistry;
use App\Intelligence\Data\Providers\MviImport;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Liberu\Foundation\Organizations\Models\Team;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;

/*
 * Synthetic MVI exports only (made-up addresses, no personal data): the real layout is confirmed with the team's first
 * file, so these cover the header-driven reading in CSV, XML and .xlsx, the row checks and the deduplication (#219).
 */

const MVI_CSV = "Consulta MVI sintética, prueba\n(sin datos personales)\n\n"
    ."Fecha inscripción;Dirección;Número;Municipio;CP;Tipo;Superficie construida;Precio;Precio m²;Año construcción;Referencia catastral\n"
    ."14/05/2026;CALLE SINTÉTICA;4;Sagunto;46520;Vivienda colectiva;90;185.000,00 €;2.055,56;1998;5910612YJ4251S0012RD\n"
    ."2026-03-02;Avenida Prueba;12;Sagunto;46520;Unifamiliar adosada;;240.000;1.600;2005;\n"
    ."31/02/2026;Calle Falsa;1;Sagunto;46520;Piso;80;150.000;;;\n"
    ."15/01/2027;Calle Futura;2;Sagunto;46520;Piso;80;150.000;;;\n"
    ."01/06/2026;Calle Descuadre;3;Sagunto;46520;Piso;100;150.000;3.000;;\n"
    .";;;;;;;;;;\n"
    ."2026T2;Calle Trimestre;5;Gandia;46701;Local;60;90.000;;;\n";

beforeEach(function () {
    Storage::fake('local');
    $this->ana = User::factory()->create();
    $this->team = Team::factory()->create(['user_id' => $this->ana->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->consulta = CarbonImmutable::parse('2026-12-19');
    $this->closings = fn (int $team, array $q = []): array => app(ProviderRegistry::class)
        ->query(ClosedTransactionSource::class, new MarketQuery(...$q + ['filtros' => ['team_id' => $team]]), $team)->observations;
});

it('imports the witnesses of a CSV export with provenance, refuses the rows that do not fit and keeps the original', function () {
    $summary = MviImport::import(MVI_CSV, 'consulta-sagunto.csv', $this->team->id, $this->ana->id, $this->consulta);

    expect($summary)->toMatchArray(['importadas' => 3, 'repetidas' => 0, 'rechazadas' => 3])
        ->and(array_column($summary['rechazos'], 'fila'))->toBe([7, 8, 9])
        ->and($summary['rechazos'][0]['motivo'])->toContain('fecha no válida')
        ->and($summary['rechazos'][1]['motivo'])->toContain('posterior a la consulta')
        ->and($summary['rechazos'][2]['motivo'])->toContain('no cuadran');

    $first = Transaction::query()->whereDate('fecha_cierre', '2026-05-14')->sole();
    expect($first->only(['team_id', 'origen', 'evidencia', 'operacion', 'tipologia', 'municipio_ine', 'codigo_postal', 'referencia_catastral', 'superficie_construida_origen']))
        ->toBe(['team_id' => $this->team->id, 'origen' => 'proveedor', 'evidencia' => 'registral', 'operacion' => 'venta', 'tipologia' => 'piso',
            'municipio_ine' => '46220', 'codigo_postal' => '46520', 'referencia_catastral' => '5910612YJ4251S0012RD', 'superficie_construida_origen' => 'escritura'])
        ->and((float) $first->precio)->toBe(185000.0)
        ->and((float) $first->superficie_construida)->toBe(90.0)
        ->and($first->procedencia)->toBe(Provenance::Oficial)
        ->and($first->obtenido_en->toDateString())->toBe('2026-12-19')
        ->and($first->source->clave)->toBe('mvi')
        ->and($first->atributos)->toMatchArray(['direccion' => 'Calle Sintética 4', 'municipio' => 'Sagunto', 'eur_m2' => 2055.56, 'ano_construccion' => 1998,
            'tipo_mvi' => 'Vivienda colectiva', 'fecha_precision' => 'dia', 'cita' => 'MVI – Colegio de Registradores', 'fecha_consulta' => '2026-12-19',
            'importacion_id' => $summary['importacion'], 'fila' => 5]);

    $derived = Transaction::query()->whereDate('fecha_cierre', '2026-03-02')->sole();
    expect((float) $derived->superficie_construida)->toBe(150.0)->and($derived->tipologia)->toBe('casa');

    $quarter = Transaction::query()->whereDate('fecha_cierre', '2026-04-01')->sole();
    expect($quarter->municipio_ine)->toBe('46131')->and($quarter->tipologia)->toBe('local')->and($quarter->atributos['fecha_precision'])->toBe('trimestre');

    $import = DB::table('clarto_ii_imports')->sole();
    $sha = hash('sha256', MVI_CSV);
    expect($import->sha256)->toBe($sha)
        ->and((int) $import->user_id)->toBe($this->ana->id)
        ->and($import->consultado_en)->toBe('2026-12-19')
        ->and((int) $import->rechazadas)->toBe(3);
    Storage::disk('local')->assertExists("inteligencia/mvi/{$this->team->id}/{$sha}.csv");

    $source = Source::key('mvi');
    expect($source->allows('almacenar'))->toBeTrue()->and($source->allows('entrenamiento'))->toBeFalse();
});

it('imports nothing twice: the same file again, or a later export that overlaps it', function () {
    MviImport::import(MVI_CSV, 'consulta-sagunto.csv', $this->team->id, $this->ana->id, $this->consulta);
    $again = MviImport::import(MVI_CSV, 'consulta-sagunto (1).csv', $this->team->id, $this->ana->id, $this->consulta);

    expect($again)->toMatchArray(['importadas' => 0, 'repetidas' => 3, 'rechazadas' => 3])
        ->and(DB::table('clarto_ii_imports')->count())->toBe(1)
        ->and(Transaction::query()->count())->toBe(3);

    $xml = '<?xml version="1.0" encoding="UTF-8"?><consulta>'
        .'<testigo fecha="14/05/2026" precio="185000" superficie="90" municipio="Sagunto" cp="46520"><direccion>Calle Sintética</direccion><numero>4</numero><referencia_catastral>5910612YJ4251S0012RD</referencia_catastral></testigo>'
        .'<testigo><fecha>2026-07-10</fecha><precio>210000.50</precio><superficie>100</superficie><municipio>Sagunto</municipio><cp>46500</cp><direccion>Calle XML</direccion></testigo>'
        .'</consulta>';
    $overlap = MviImport::import($xml, 'consulta.xml', $this->team->id, null, $this->consulta);

    expect($overlap)->toMatchArray(['importadas' => 1, 'repetidas' => 1, 'rechazadas' => 0])
        ->and(Transaction::query()->whereDate('fecha_cierre', '2026-07-10')->sole()->municipio_ine)->toBe('46220');

    // Another company imports its own copy: the witnesses are per team.
    expect(MviImport::import(MVI_CSV, 'otra.csv', $this->other->id, null, $this->consulta)['importadas'])->toBe(3);
});

it('reads an .xlsx export with spreadsheet dates and refuses files it cannot use', function () {
    $path = tempnam(sys_get_temp_dir(), 'mvi-test').'.xlsx';
    $writer = new XlsxWriter();
    $writer->openToFile($path);
    $writer->addRow(Row::fromValues(['Testigos MVI (sintético)']));
    $writer->addRow(Row::fromValues(['Fecha', 'Precio', 'Superficie', 'Municipio']));
    $writer->addRow(Row::fromValues([(float) CarbonImmutable::create(1899, 12, 30)->diffInDays('2026-05-14'), 99000, 60, 'Gandia']));
    $writer->close();
    $bytes = (string) file_get_contents($path);
    unlink($path);

    expect(MviImport::import($bytes, 'consulta.xlsx', $this->team->id, null, $this->consulta))->toMatchArray(['importadas' => 1, 'rechazadas' => 0])
        ->and(Transaction::query()->sole()->fecha_cierre->toDateString())->toBe('2026-05-14')
        ->and(Transaction::query()->sole()->municipio_ine)->toBe('46131');

    expect(fn () => MviImport::import("Fecha;Dirección\n01/01/2026;Calle", 'mal.csv', $this->team->id, null, $this->consulta))
        ->toThrow(RuntimeException::class, 'falta precio, superficie o €/m²');
    expect(fn () => MviImport::import('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY a "b">]><x/>', 'mal.xml', $this->team->id, null, $this->consulta))
        ->toThrow(RuntimeException::class, 'DOCTYPE');
    expect(DB::table('clarto_ii_imports')->count())->toBe(1);
});

it('gives the stored closings to comparables and studies: MVI witnesses and own closings, per company', function () {
    MviImport::import(MVI_CSV, 'consulta-sagunto.csv', $this->team->id, $this->ana->id, $this->consulta);
    Transaction::query()->create(['team_id' => $this->team->id, 'source_id' => Source::key('clarto')->id, 'origen' => 'clarto', 'evidencia' => 'cierre_clarto',
        'operacion' => 'venta', 'precio' => 176000, 'fecha_cierre' => '2026-11-30', 'superficie_construida' => 88, 'superficie_construida_origen' => 'ficha',
        'municipio_ine' => '46220', 'procedencia' => Provenance::Observado, 'obtenido_en' => now(), 'licencia' => 'propia']);

    $obs = collect(($this->closings)($this->team->id, ['municipioIne' => '46220']));
    expect($obs->pluck('source')->countBy()->all())->toEqual(['mvi' => 2, 'clarto' => 1])
        ->and($obs->every(fn (Observation $o): bool => $o->kind === Observation::TRANSACTION))->toBeTrue();
    $mvi = $obs->firstWhere('source', 'mvi');
    expect($mvi->procedencia)->toBe(Provenance::Oficial)
        ->and($mvi->atributos)->toMatchArray(['evidencia' => 'registral', 'cita' => 'MVI – Colegio de Registradores', 'fecha_consulta' => '2026-12-19', 'precio' => 240000.0])
        ->and($mvi->licencia)->toContain('Certificado personal');

    expect(collect(($this->closings)($this->team->id, ['municipioIne' => '46220', 'desde' => '2026-04-01']))->pluck('atributos.fecha_cierre')->sort()->values()->all())
        ->toBe(['2026-05-14', '2026-11-30'])
        ->and(($this->closings)($this->other->id, ['municipioIne' => '46220']))->toBe([]);
});

it('imports from the command line with the consultation date and a default municipality', function () {
    $file = tempnam(sys_get_temp_dir(), 'mvi-cmd').'.csv';
    file_put_contents($file, "fecha,precio,superficie\n2026-10-01,130000,70\n2026-10-02,abc,70\n");

    expect(Artisan::call('clarto:inteligencia-mvi-importar', ['fichero' => $file, '--team' => $this->team->id, '--usuario' => $this->ana->id,
        '--consulta' => '2026-12-18', '--municipio' => '46220']))->toBe(0)
        ->and(Artisan::output())->toContain('MVI: 1 testigos importados, 0 repetidos, 1 filas rechazadas.')->toContain('fila 3: precio no válido');
    expect(Transaction::query()->sole()->only(['municipio_ine', 'team_id']))->toBe(['municipio_ine' => '46220', 'team_id' => $this->team->id])
        ->and(DB::table('clarto_ii_imports')->value('consultado_en'))->toBe('2026-12-18');

    expect(Artisan::call('clarto:inteligencia-mvi-importar', ['fichero' => $file]))->toBe(2);
    unlink($file);
});
