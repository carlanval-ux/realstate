<?php

declare(strict_types=1);

use App\Models\User;
use App\Signing\DocxPdf;
use App\Signing\FormTemplate;
use App\Transfers\Documents;
use App\Transfers\Fees\Calculator;
use App\Transfers\Models\DocumentRequest;
use App\Transfers\Models\Payer;
use App\Transfers\Models\Person;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Transfer;
use App\Transfers\PrivateSetup;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Tests\Support\TransferDocx;
use Tests\Support\TransferTariff;

require_once __DIR__.'/../Intelligence/StudyHelpers.php';

// Every figure and every person here is invented.
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-03-10 11:00', 'Europe/Madrid')->utc());
    Storage::fake(config('firma.disk'));
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create(['user_id' => $this->user->id]);
    $this->people = [
        'vendedor' => ['nombre' => 'Alfredo Ficticio', 'nif' => '00000000A', 'direccion' => 'Calle Alfa, 1', 'municipio' => 'Sagunto'],
        'comprador' => ['nombre' => 'Berta Inventada', 'nif' => '00000000B', 'direccion' => 'Avenida Beta, 2', 'municipio' => 'Valencia'],
    ];

    /** An issued quote, as App\Transfers\Quotes leaves it. */
    $this->quote = function (array $entrada, array $fields = [], string $estado = 'emitido'): Quote {
        $entrada = ['precio' => '1400', ...$entrada];
        $result = Calculator::calculate(TransferTariff::values(), $entrada);
        $quote = Quote::query()->create(['team_id' => $this->team->id, 'user_id' => $this->user->id, 'entrada' => Calculator::clean($entrada), 'resultado' => $result, 'total_cents' => $result['total'],
            'negocio' => ['nombre' => 'Bar Ficticio', 'actividad' => 'Hostelería', 'titular' => 'Titular Reservado', 'direccion' => 'Calle Gamma, 3', 'municipio' => 'Sagunto'], ...$fields]);
        foreach ($result['pagadores'] as $i => $payer) {
            $quote->payers()->create(['clave' => $payer['clave'], 'rol' => $payer['rol'], 'orden' => $i, 'porcentaje' => $payer['porcentaje'], 'servicio_cents' => $payer['servicio'], 'revision_cents' => $payer['revision'],
                'base_cents' => $payer['base'], 'iva_cents' => $payer['iva'], 'total_cents' => $payer['total'], 'cliente' => $this->people[$payer['rol']]]);
        }
        if ($estado !== 'simulacion') {
            $quote->update(['estado' => $estado, 'emitido_at' => now(), 'valido_hasta' => '2027-04-09']);
        }

        return $quote->fresh();
    };
    /** Halves of A, and the review for the buyer. */
    $this->shared = fn (array $more = []): Quote => ($this->quote)(['modalidad' => 'A', 'reparto' => ['tipo' => 'mitades'], 'revision' => ['nivel' => 'focalizada', 'contrata' => 'comprador', 'areas' => ['fiscal'], 'plazo_dias' => '9'], ...$more]);
    $this->payer = fn (Quote $quote, string $clave): Payer => $quote->payers->firstWhere('clave', $clave);
    /** The same document for every type, never equal to one from before: that would not be loaded again. */
    $this->install = fn (array $texts): array => PrivateSetup::load($this->team->id, json_encode(['plantillas' => array_map(
        fn (string $tipo): array => ['clave' => 'traspaso-'.$tipo, 'nombre' => $tipo, 'docx' => base64_encode(TransferDocx::make([...$texts, '<!--'.uniqid().'-->']))], Documents::TYPES)]), $this->user);
    /** A template that prints every field there is: whatever leaks, leaks here. */
    $this->installEverything = function (Quote $quote): void {
        ($this->install)(array_map(fn (string $key): string => $key.'={{'.$key.'}}¶', array_keys(Documents::fields($quote, $quote->payers->first()))));
    };
    /** What can be made of it: the letter of a seller who does not pay it all is refused. */
    $this->papers = fn (Quote $quote, Payer $payer): array => array_values(array_diff(Documents::available($quote, $payer), $payer->servicio_cents === $quote->resultado['servicio']['base'] ? [] : ['encargo-vendedor']));
    $this->text = fn (string $tipo, Payer|Person $of, ?User $by = null): string => DocxPdf::text(Documents::docx($tipo, $of, $by)['docx']);
    /** A transfer with a seller and a buyer, who has somebody to act for them. */
    $this->transfer = function (array $fields = []): Transfer {
        $transfer = Transfer::query()->create(['team_id' => $this->team->id, 'user_id' => $this->user->id, 'nombre' => 'Bar Ficticio', 'razon_social' => 'Titular Reservado', 'actividad' => 'Hostelería',
            'direccion' => 'Calle Gamma, 3', 'municipio' => 'Sagunto', ...$fields]);
        $party = fn (string $name, string $nif, string $address): Party => Party::query()->create(['team_id' => $this->team->id, 'created_by' => $this->user->id, 'name' => $name, 'type' => 'vendor', 'metadata' => ['nif' => $nif, 'direccion' => $address]]);
        $transfer->people()->create(['rol' => 'vendedor', 'party_id' => $party('Alfredo Ficticio', '00000000A', 'Calle Alfa, 1')->id]);
        $buyer = $transfer->people()->create(['rol' => 'comprador', 'party_id' => $party('Berta Inventada', '00000000B', 'Avenida Beta, 2')->id]);
        $transfer->people()->create(['rol' => 'representante', 'party_id' => $party('Rosa Apoderada', '00000000C', 'Plaza Delta, 4')->id, 'representa_id' => $buyer->id]);

        return $transfer->fresh();
    };
    $this->one = fn (Transfer $transfer, string $rol): Person => $transfer->people()->where('rol', $rol)->sole();
});

afterEach(fn () => Carbon::setTestNow());

it('offers each payer their own documents, and none before the quote is issued', function () {
    $quote = ($this->shared)();
    expect(Documents::available($quote, ($this->payer)($quote, 'vendedor')))->toBe(['presupuesto', 'encargo-vendedor', 'anexo-reparto'])
        ->and(Documents::available($quote, ($this->payer)($quote, 'comprador')))->toBe(['presupuesto', 'encargo-comprador', 'anexo-reparto', 'anexo-revision']);

    $alone = ($this->quote)(['modalidad' => 'B']);
    expect(Documents::available($alone, $alone->payers->sole()))->toBe(['presupuesto', 'encargo-vendedor'])
        ->and(Documents::available($quote, $alone->payers->sole()))->toBe([]);   // of another quote

    $review = ($this->quote)(['modalidad' => null, 'precio' => null, 'revision' => ['nivel' => 'focalizada', 'contrata' => 'comprador']]);
    expect(Documents::available($review, $review->payers->sole()))->toBe(['presupuesto', 'anexo-revision']);

    $change = ($this->quote)(['modalidad' => 'B'], ['replaces_id' => $alone->id]);
    expect(Documents::available($change, $change->payers->sole()))->toBe(['presupuesto', 'encargo-vendedor', 'modificacion']);

    $draft = ($this->quote)(['modalidad' => 'B'], [], 'simulacion');
    expect(Documents::available($draft, $draft->payers->sole()))->toBe([])
        ->and(TransferTariff::refusal(fn () => Documents::docx('presupuesto', $draft->payers->sole())))->toBe('documento_no_disponible');
});

it('never tells one party what the other contracts nor who they are', function () {
    $quote = ($this->shared)();
    ($this->installEverything)($quote);
    $ofBuyer = ['00000000B', 'Avenida Beta', '1.111,00', '1.344,31', '1.181,00', '1.429,01', 'focalizada', 'inventado C', 'inventada C', 'Servicio inventado A comprador', 'Fiscal'];
    $ofSeller = ['00000000A', 'Calle Alfa', 'Titular Reservado', 'Servicio inventado A vendedor'];

    foreach (['vendedor' => [$ofBuyer, 'Berta'], 'comprador' => [$ofSeller, 'Alfredo']] as $clave => [$secrets, $name]) {
        $payer = ($this->payer)($quote, $clave);
        foreach (($this->papers)($quote, $payer) as $tipo) {
            $text = ($this->text)($tipo, $payer);
            foreach ($secrets as $secret) {
                expect($text)->not->toContain($secret);
            }
            // The annex that shares the service out is the only one that names the other, with the share and nothing else.
            expect(str_contains($text, $name))->toBe($tipo === 'anexo-reparto');
        }
    }

    // And in that annex nobody sees the review, not even whoever orders it: both sides hold the same one.
    $annex = ($this->text)('anexo-reparto', ($this->payer)($quote, 'comprador'));
    foreach (['1.111,00', '1.344,31', '1.429,01', 'focalizada', 'inventado C', 'inventada C'] as $secret) {
        expect($annex)->not->toContain($secret);
    }
    expect($annex)->toContain('reparto_1_nombre=Alfredo Ficticio¶')->toContain('reparto_2_cuota=50 %¶')->toContain('reparto_2_importe=70,00 €¶')->toContain('servicio_total=84,70 €¶');
});

it('says what each one pays, and the parts add up to it', function () {
    $quote = ($this->shared)();
    expect(Documents::fields($quote, ($this->payer)($quote, 'vendedor')))->toMatchArray([
        'cliente_nombre' => 'Alfredo Ficticio', 'cliente_domicilio' => 'Calle Alfa, 1, Sagunto', 'cliente_parte' => 'Vendedor', 'negocio_titular' => 'Titular Reservado',
        'servicio' => 'Comercialización e intermediación integral', 'servicio_honorarios' => '140,00 €', 'reparto_propio' => '50 % de los honorarios del servicio',
        'base' => '70,00 €', 'iva_porcentaje' => '21 %', 'iva' => '14,70 €', 'total' => '84,70 €', 'revision' => null, 'revision_base' => null, 'area_fiscal' => null,
        'hitos_servicio' => '20 % Hito inventado A1; 80 % Hito inventado A2', 'fecha' => '10/03/2027', 'valido_hasta' => '09/04/2027', 'anexos' => 'Anexo de distribución de honorarios',
    ])->and(Documents::fields($quote, ($this->payer)($quote, 'comprador')))->toMatchArray([
        'negocio_titular' => null, 'servicio_base' => '70,00 €', 'servicio_iva' => '14,70 €', 'servicio_total' => '84,70 €', 'revision' => 'Revisión focalizada', 'revision_base' => '1.111,00 €',
        'revision_iva' => '233,31 €', 'revision_total' => '1.344,31 €', 'base' => '1.181,00 €', 'iva' => '248,01 €', 'total' => '1.429,01 €', 'area_fiscal' => 'Sí', 'area_laboral' => null,
        'revision_plazo' => '9', 'revision_autonoma' => null, 'anexos' => 'Anexo de distribución de honorarios, Anexo de revisión independiente',
    ]);

    $amounts = ($this->quote)(['modalidad' => 'A', 'reparto' => ['tipo' => 'importes', 'pagadores' => [['clave' => 'p1', 'rol' => 'vendedor', 'valor' => '80'], ['clave' => 'p2', 'rol' => 'vendedor', 'valor' => '60']]]]);
    expect(Documents::fields($amounts, ($this->payer)($amounts, 'p2')))->toMatchArray(['reparto_propio' => '60,00 € de los honorarios del servicio', 'reparto_1_cuota' => 'Importe pactado', 'reparto_2_importe' => '60,00 €', 'reparto_3_nombre' => null]);

    $thirds = ($this->quote)(['modalidad' => 'A', 'reparto' => ['tipo' => 'porcentajes', 'pagadores' => [
        ['clave' => 'p1', 'rol' => 'vendedor', 'valor' => '33.3333'], ['clave' => 'p2', 'rol' => 'vendedor', 'valor' => '33.3333'], ['clave' => 'p3', 'rol' => 'comprador', 'valor' => '33.3334']]]]);
    expect(Documents::fields($thirds, ($this->payer)($thirds, 'p3'))['reparto_3_cuota'])->toBe('33,3334 %')
        ->and(Documents::euros(123456789))->toBe('1.234.567,89 €')->and(Documents::euros(-5))->toBe('-0,05 €');
});

it('writes only the formula contracted, only for A and only in the engagement letter', function () {
    $formula = function (array $entrada): ?string {
        $quote = ($this->quote)($entrada);

        return Documents::fields($quote, $quote->payers->sole())['formula'];
    };
    expect($formula(['modalidad' => 'A', 'precio' => '800']))->toBe('importe fijo de 100,00 €')
        ->and($formula(['modalidad' => 'A']))->toBe('100,00 € más el 10 % del exceso sobre 1.000,00 €')
        ->and($formula(['modalidad' => 'A', 'precio' => '3000']))->toBe('el 11 % del precio final de traspaso, con un mínimo de 250,00 €')
        ->and($formula(['modalidad' => 'B']))->toBeNull();

    $quote = ($this->shared)();
    ($this->installEverything)($quote);
    foreach ([...$quote->payers, ...($this->quote)(['modalidad' => 'A'])->payers] as $payer) {
        foreach (($this->papers)($payer->quote, $payer) as $tipo) {
            $text = ($this->text)($tipo, $payer);
            expect(str_contains($text, 'del exceso sobre'))->toBe(str_starts_with($tipo, 'encargo-'));
            // Other brackets and prices of the schedule.
            foreach (['11 %', '7 %', '3 %', '250,00', '2.200,00', '7.100,00', '120,00', '310,01', '777,77', '2.222,22'] as $other) {
                expect($text)->not->toContain('='.$other)->not->toContain(' '.$other);
            }
        }
    }
});

it('says whose price it is, and only the final one closes the fees', function (string $origin, bool $estimate) {
    $quote = ($this->quote)(['modalidad' => 'A', 'origen_precio' => $origin]);
    $fields = Documents::fields($quote, $quote->payers->sole());
    foreach (Calculator::ORIGINS as $one) {
        expect($fields['precio_'.$one])->toBe($one === $origin ? '1.400,00 €' : null);
    }
    expect($fields['precio_traspaso'])->toBe('1.400,00 €')->and($fields['honorarios_estimados'])->toBe($estimate ? 'Sí' : null)
        ->and($fields['honorarios_cerrados'])->toBe($estimate ? null : 'Sí')->and($fields['formula'])->toBe($estimate ? '100,00 € más el 10 % del exceso sobre 1.000,00 €' : null);
})->with(['inicial' => ['inicial', true], 'recomendado' => ['recomendado', true], 'definitivo' => ['definitivo', false]]);

it('takes a quote made before the origin of its price was kept as one on the initial price', function () {
    $quote = ($this->quote)(['modalidad' => 'A']);
    DB::table('clarto_transfer_quotes')->where('id', $quote->id)->update(['entrada' => json_encode(Arr::except($quote->entrada, 'origen_precio'))]);
    $quote = $quote->fresh();
    expect(Documents::fields($quote, $quote->payers->sole()))->toMatchArray(['precio_inicial' => '1.400,00 €', 'honorarios_estimados' => 'Sí']);
});

it('lists the documents of the business with a box each, in Spanish whatever the screen', function () {
    app()->setLocale('en');
    $quote = ($this->quote)(['modalidad' => 'A']);
    $fields = Documents::fields($quote, $quote->payers->sole());
    $list = trans('traspasos_documentacion.lista', [], 'es');
    expect(array_keys($list))->toBe(['contabilidad', 'impuestos', 'bienes', 'local', 'licencias', 'titularidad', 'personal'])
        ->and($fields['documentos_valoracion_local'])->toBe("□  Contrato de alquiler, anexos y últimos recibos\u{2028}□  Fianza, garantías y comunicaciones con el arrendador");
    $keys = array_merge(...array_map(fn (array $group): array => array_keys($group['documentos']), array_values($list)));
    expect($keys)->toHaveCount(22)->and(array_unique($keys))->toHaveCount(22)->and(array_diff(DocumentRequest::RESERVED, array_keys($list)))->toBe([]);
    foreach (['en', 'tr'] as $locale) {
        expect(array_keys(Arr::dot(trans('traspasos_documentacion', [], $locale))))->toBe(array_keys(Arr::dot(trans('traspasos_documentacion', [], 'es'))));
    }
});

it('makes the letter of the seller only when the seller pays it all', function () {
    ($this->install)(['{{aviso_borrador}} {{cliente_nombre}}']);
    $refusal = fn (Quote $quote): ?string => TransferTariff::refusal(fn () => Documents::docx('encargo-vendedor', ($this->payer)($quote, 'vendedor')));

    expect($refusal(($this->shared)()))->toBe('encargo_repartido')
        ->and($refusal(($this->quote)(['modalidad' => 'B', 'reparto' => ['tipo' => 'comprador'], 'revision' => ['nivel' => 'focalizada', 'contrata' => 'vendedor']])))->toBe('documento_no_disponible')
        ->and($refusal(($this->quote)(['modalidad' => 'A', 'revision' => ['nivel' => 'focalizada', 'contrata' => 'comprador']])))->toBeNull()
        ->and($refusal(($this->quote)(['modalidad' => 'B'])))->toBeNull();
});

it('says the fixed part of the fees of A, also when the price is closed', function (array $entrada, ?string $fixed) {
    $quote = ($this->quote)(['modalidad' => 'A', ...$entrada]);
    expect(Documents::fields($quote, $quote->payers->first())['importe_fijo'])->toBe($fixed);
})->with([
    'fixed and a share of the excess' => [[], '100,00 €'],
    'with its minimum' => [['precio' => '3000'], '250,00 €'],
    'on the final price' => [['origen_precio' => 'definitivo'], '100,00 €'],
    'at a closed price' => [['suplementos' => ['urgencia']], '100,00 €'],
    'without a formula' => [['modalidad' => 'B'], null],
    'the review alone' => [['modalidad' => null, 'precio' => null, 'revision' => ['nivel' => 'focalizada', 'contrata' => 'comprador']], null],
]);

it('says the fixed part at a closed price apart, and both only in the letter of the seller', function () {
    $fields = function (array $entrada): array {
        $quote = ($this->quote)($entrada);

        return Arr::only(Documents::fields($quote, $quote->payers->sole()), ['importe_fijo', 'importe_fijo_cerrado']);
    };
    expect($fields(['modalidad' => 'A']))->toBe(['importe_fijo' => '100,00 €', 'importe_fijo_cerrado' => null])
        ->and($fields(['modalidad' => 'A', 'origen_precio' => 'definitivo']))->toBe(['importe_fijo' => '100,00 €', 'importe_fijo_cerrado' => '100,00 €'])
        ->and($fields(['modalidad' => 'B']))->toBe(['importe_fijo' => null, 'importe_fijo_cerrado' => null]);

    $quote = ($this->quote)(['modalidad' => 'A', 'origen_precio' => 'definitivo']);
    ($this->installEverything)($quote);
    foreach (['presupuesto' => '', 'encargo-vendedor' => '100,00 €'] as $tipo => $fixed) {
        expect(($this->text)($tipo, $quote->payers->sole()))->toContain('importe_fijo='.$fixed.'¶')->toContain('importe_fijo_cerrado='.$fixed.'¶');
    }
});

it('leaves the marks of the signature in what is sent, and takes them out of what is downloaded', function () {
    $quote = ($this->quote)(['modalidad' => 'B']);
    $payer = $quote->payers->sole();
    ($this->install)(['{{aviso_borrador}} {{cliente_nombre}}', '{{Firma CLIENTE;type=signature;role=CLIENTE;width=200;height=40}}', 'Fin']);
    expect(($this->text)('encargo-vendedor', $payer))->toBe('BORRADOR · PENDIENTE DE REVISIÓN PROFESIONAL Alfredo FicticioFin')
        ->and(TransferTariff::refusal(fn () => Documents::forSigning('encargo-vendedor', $payer)))->toBe('traspasos_firma.motivos.plantilla_borrador');

    FormTemplate::query()->where('key', 'traspaso-encargo-vendedor')->update(['status' => 'activo']);
    $made = Documents::forSigning('encargo-vendedor', $payer);
    expect($made['template']->key)->toBe('traspaso-encargo-vendedor')->and($made['values'])->toMatchArray(['cliente_nombre' => 'Alfredo Ficticio'])->not->toHaveKey('aviso_borrador')
        ->and(DocxPdf::text(DocxPdf::fill(Storage::disk(config('firma.disk'))->get($made['template']->pdf_path), $made['values'], [], [])))->toContain('{{Firma CLIENTE;type=signature;role=CLIENTE')
        ->and(TransferTariff::refusal(fn () => Documents::forSigning('presupuesto', $payer)))->toBe('traspasos_firma.motivos.no_se_firma');

    ($this->install)(['{{aviso_borrador}} {{Firma;type=signature;</w:t></w:r><w:r><w:t>role=CLIENTE}}']);
    expect(TransferTariff::refusal(fn () => Documents::docx('presupuesto', $payer)))->toBe('plantilla_rota');
});

it('makes the papers of each person of a transfer, and none of somebody else', function () {
    $transfer = ($this->transfer)();
    expect(array_map(fn (string $rol): array => Documents::personal(($this->one)($transfer, $rol)), ['vendedor', 'comprador', 'representante']))->toBe([
        ['solicitud-documentacion', 'acta-entrega'], Documents::PERSONAL, ['confidencialidad']]);
    ($this->install)(['{{aviso_borrador}} {{cliente_nombre}}']);
    $quote = ($this->quote)(['modalidad' => 'B']);
    expect(TransferTariff::refusal(fn () => Documents::docx('confidencialidad', ($this->one)($transfer, 'vendedor'))))->toBe('traspasos_firma.motivos.no_corresponde')
        ->and(TransferTariff::refusal(fn () => Documents::docx('presupuesto', ($this->one)($transfer, 'vendedor'))))->toBe('traspasos_firma.motivos.no_corresponde')
        ->and(TransferTariff::refusal(fn () => Documents::docx('acta-entrega', $quote->payers->sole())))->toBe('documento_no_disponible');
});

it('does not tell one person who the other is, nor which business it is before they sign the confidentiality', function () {
    $transfer = ($this->transfer)(['precios' => ['definitivo' => '1400.50']]);
    $transfer->requests()->create(['nombre' => 'Escritura', 'categoria' => 'local', 'parte' => 'comprador']);
    foreach ($transfer->people as $person) {
        foreach (Documents::personal($person) as $tipo) {
            $made = Documents::forPerson($tipo, $person);
            ($this->install)(['{{aviso_borrador}}', ...array_map(fn (string $key): string => $key.'={{'.$key.'}}¶', array_keys($made))]);
            $paper = Documents::docx($tipo, $person);
            $text = DocxPdf::text($paper['docx']).$paper['nombre'];
            $others = ['Titular Reservado', ...match ($person->rol) {
                'vendedor' => ['Berta', 'Beta', '00000000B', 'Rosa', '00000000C'],
                'comprador' => ['Alfredo', 'Alfa', '00000000A'],
                default => ['Alfredo', 'Alfa', '00000000A', 'Berta', 'Beta', '00000000B'],
            }];
            foreach ([...$others, ...($tipo === 'confidencialidad' ? ['Bar Ficticio', 'bar-ficticio', 'Gamma', 'Sagunto', '1.400,50'] : [])] as $secret) {
                expect($text)->not->toContain($secret);
            }
            expect($paper['nombre'])->toStartWith($transfer->referencia.'-'.$tipo);
        }
    }
    // One that asks for it is refused instead of leaving a blank.
    ($this->install)(['{{aviso_borrador}} {{negocio_nombre}}']);
    expect(TransferTariff::refusal(fn () => Documents::docx('confidencialidad', ($this->one)($transfer, 'comprador'))))->toBe('plantilla_rota');
    expect(Documents::forPerson('acta-entrega', ($this->one)($transfer, 'comprador')))->toMatchArray(['cliente_comprador' => 'Sí', 'cliente_vendedor' => null, 'precio_definitivo' => '1.400,50 €',
        'negocio_nombre' => 'Bar Ficticio', 'cliente_firmante' => 'Rosa Apoderada', 'cliente_representante' => 'Rosa Apoderada, NIF 00000000C', 'cliente_nif' => '00000000B', 'cliente_domicilio' => 'Avenida Beta, 2'])
        ->and(Documents::forPerson('acta-entrega', ($this->one)(($this->transfer)(), 'vendedor')))->toMatchArray(['cliente_vendedor' => 'Sí', 'precio_definitivo' => null]);
});

it('asks each one for what they still have to bring, and for the whole list while nobody has prepared it', function () {
    $transfer = ($this->transfer)();
    $asked = fn (string $rol, ?User $by = null): ?string => Documents::forPerson('solicitud-documentacion', ($this->one)($transfer, $rol), $by)['documentos_solicitados'];
    expect(explode("\u{2028}", $asked('vendedor')))->toHaveCount(22)->each->toStartWith('•  ')
        ->and(TransferTariff::refusal(fn () => $asked('comprador')))->toBe('traspasos_firma.motivos.sin_documentos');

    $add = fn (string $name, array $more = []) => $transfer->requests()->create(['nombre' => $name, 'categoria' => 'local', 'parte' => 'vendedor', ...$more]);
    $add('Pendiente');
    $add('Recibido', ['estado' => 'recibido']);
    $add('Caducado', ['estado' => 'validado', 'caduca_el' => '2027-03-01']);
    $add('Del comprador', ['parte' => 'comprador']);
    $add('De otra persona', ['person_id' => ($this->one)($transfer, 'comprador')->id]);
    $add('Reservado', ['categoria' => 'contabilidad']);
    $list = trans('traspasos_documentacion.lista', [], 'es');
    $transfer->requests()->create(['clave' => 'cuentas-inventada', 'nombre' => $given = array_first($list['contabilidad']['documentos']), 'categoria' => 'contabilidad', 'parte' => 'vendedor', 'estado' => 'recibido']);
    $items = fn (string $text): array => array_map(fn (string $line): string => mb_substr($line, 3), explode("\u{2028}", $text));
    // Whoever may know of the reserved ones: what is missing and nothing else.
    $finance = b4Role(User::factory()->create(['current_team_id' => $this->team->id]), $this->team, 'admin');
    expect($items($asked('vendedor', $finance)))->toBe(['Pendiente', 'Caducado', 'Reservado'])->and($asked('comprador', $finance))->toBe('•  Del comprador');
    // Anybody else: all the usual reserved ones, also what has already come, and never those written by hand.
    $reserved = array_merge(...array_values(array_map(fn (array $group): array => array_values($group['documentos']), Arr::only($list, DocumentRequest::RESERVED))));
    foreach ([null, b4Role(User::factory()->create(['current_team_id' => $this->team->id]), $this->team, 'staff')] as $by) {
        expect($items($asked('vendedor', $by)))->toBe(['Pendiente', 'Caducado', ...$reserved])->toContain($given)->and($asked('comprador', $by))->toBe('•  Del comprador');
    }
});

it('keeps adjustments, discounts, notes and reasons out of the documents', function () {
    $before = ($this->quote)(['modalidad' => 'A']);
    $quote = ($this->quote)([
        'modalidad' => 'A', 'suplementos' => ['urgencia'],
        'ajustes' => [['sobre' => 'servicio', 'signo' => 'descuento', 'tipo' => 'importe', 'valor' => '63.33', 'concepto' => 'Rebaja reservada']],
        'complejidad' => ['factores' => ['contingencias'], 'notas' => 'Nota reservada'],
    ], ['replaces_id' => $before->id, 'motivo_cambio' => 'Motivo reservado', 'titulo' => 'Escenario reservado', 'aprobacion' => ['estado' => 'aprobada', 'nota' => 'Permiso reservado'], 'conflicto' => ['nota' => 'Conflicto reservado']]);
    ($this->installEverything)($quote);
    $payer = $quote->payers->sole();

    expect(Documents::available($quote, $payer))->toContain('modificacion');
    foreach (Documents::available($quote, $payer) as $tipo) {
        $text = ($this->text)($tipo, $payer);
        expect($text)->toContain('servicio_honorarios=110,00 €¶')->toContain('honorarios_cerrados=Sí¶')->toContain('suplementos=Urgencia¶')->toContain('formula=¶');
        foreach (['reservad', '63,33', '33,33', '140,00', '173,33', 'contingencias'] as $secret) {
            expect($text)->not->toContain($secret);
        }
    }
    expect(($this->text)('modificacion', $payer))->toContain('anterior_referencia='.$before->referencia.'¶');
});

it('asks for the tax ID and the address in what is signed, and for a name everywhere', function () {
    $quote = ($this->quote)(['modalidad' => 'B']);
    ($this->install)(['{{aviso_borrador}} {{referencia}} {{cliente_nombre}}']);
    $payer = $quote->payers->sole();
    $payer->update(['cliente' => ['nombre' => 'Alfredo Ficticio']]);

    expect(TransferTariff::refusal(fn () => Documents::docx('presupuesto', $payer->fresh())))->toBeNull()
        ->and(TransferTariff::refusal(fn () => Documents::docx('encargo-vendedor', $payer->fresh())))->toBe('faltan_campos');
    $payer->update(['cliente' => ['nif' => '00000000A', 'direccion' => 'Calle Alfa, 1']]);
    expect(TransferTariff::refusal(fn () => Documents::docx('presupuesto', $payer->fresh())))->toBe('faltan_campos');
});

it('uses the active template or, while there is none, the latest draft with its notice in sight', function () {
    $quote = ($this->quote)(['modalidad' => 'B']);
    $payer = $quote->payers->sole();
    $version = fn (int $number) => FormTemplate::query()->where('key', 'traspaso-presupuesto')->where('version', $number);
    expect(TransferTariff::refusal(fn () => Documents::docx('presupuesto', $payer)))->toBe('sin_plantilla');

    ($this->install)(['Uno {{cliente_nombre}}']);
    expect(TransferTariff::refusal(fn () => Documents::docx('presupuesto', $payer)))->toBe('plantilla_sin_aviso');

    ($this->install)(['{{#aviso_borrador}}{{aviso_borrador}}{{/aviso_borrador}} Dos {{cliente_nombre}}']);
    expect(Documents::docx('presupuesto', $payer))->toMatchArray(['borrador' => true, 'nombre' => $quote->referencia.'-presupuesto-alfredo-ficticio'])
        ->and(($this->text)('presupuesto', $payer))->toBe('BORRADOR · PENDIENTE DE REVISIÓN PROFESIONAL Dos Alfredo Ficticio');

    $version(1)->update(['status' => 'activo']);
    expect(Documents::docx('presupuesto', $payer)['borrador'])->toBeFalse()->and(($this->text)('presupuesto', $payer))->toBe('Uno Alfredo Ficticio');

    $version(1)->update(['status' => 'retirado']);
    $version(2)->update(['status' => 'activo']);
    expect(($this->text)('presupuesto', $payer))->toBe(' Dos Alfredo Ficticio');
});

it('refuses a template with a field nobody fills or one Word has cut in two', function (string $xml) {
    $quote = ($this->quote)(['modalidad' => 'B']);
    ($this->install)(['{{aviso_borrador}}', $xml]);
    expect(TransferTariff::refusal(fn () => Documents::docx('presupuesto', $quote->payers->sole())))->toBe('plantilla_rota');
})->with(['unknown' => 'Hola {{no_existe}}', 'cut in two' => 'Hola {{cliente_</w:t></w:r><w:r><w:t>nombre}}']);

it('turns the lines of a value into lines of the document, safely', function () {
    $filled = DocxPdf::fill(TransferDocx::make(['{{uno}}', '{{dos}}']), ['uno' => "A < B\u{2028}C", 'dos' => 'Sin cambios'], [], []);
    expect(TransferDocx::read($filled))->toContain('A &lt; B</w:t><w:br/><w:t xml:space="preserve">C</w:t>')->toContain('>Sin cambios</w:t>');

    $quote = ($this->quote)(['modalidad' => 'B'], ['negocio' => ['nombre' => 'Bar Ficticio', 'bienes' => "Barra\r\nMesas {{total}} & <sillas>\x07"]]);
    $payer = $quote->payers->sole();
    expect(Documents::fields($quote, $payer)['negocio_bienes'])->toBe("Barra\u{2028}Mesas {total} & <sillas>");
    ($this->install)(['{{aviso_borrador}}', '{{negocio_bienes}}']);
    $xml = TransferDocx::read(Documents::docx('presupuesto', $payer)['docx']);
    expect($xml)->toContain('Barra</w:t><w:br/>')->toContain('{total} &amp; &lt;sillas&gt;')->and((new DOMDocument())->loadXML($xml))->toBeTrue();
});

it('hands over the PDF, or says why there is none', function () {
    $quote = ($this->quote)(['modalidad' => 'B']);
    ($this->install)(['{{aviso_borrador}} {{cliente_nombre}}']);
    $payer = $quote->payers->sole();
    config(['clarto.documentacion.soffice' => 'no-such-program']);
    expect(TransferTariff::refusal(fn () => Documents::make('presupuesto', $payer)))->toBe('sin_pdf');

    $program = (string) tempnam(sys_get_temp_dir(), 'soffice');
    file_put_contents($program, "#!/bin/sh\nprintf '%%PDF-1.4 fake' > documento.pdf\n");
    chmod($program, 0755);
    config(['clarto.documentacion.soffice' => $program]);
    expect(Documents::make('presupuesto', $payer))->toBe(['nombre' => $quote->referencia.'-presupuesto-alfredo-ficticio.pdf', 'pdf' => '%PDF-1.4 fake', 'borrador' => true]);
    unlink($program);
})->skipOnWindows();

it('says the same things in Spanish, English and Turkish, and writes the documents in Spanish', function () {
    $keys = fn (string $locale): array => array_keys(Arr::dot(require lang_path($locale.'/traspasos_documentos.php')));
    expect($keys('en'))->toBe($keys('es'))->and($keys('tr'))->toBe($keys('es'))
        ->and(array_keys(__('traspasos_documentos.tipos')))->toBe(Documents::TYPES)
        ->and(array_keys(__('traspasos_documentos.areas')))->toBe(Calculator::AREAS)
        ->and(array_keys(__('traspasos_documentos.partidas')))->toBe(Calculator::EXCLUSIONS);

    foreach (['documento_no_disponible', 'sin_plantilla', 'plantilla_sin_aviso', 'plantilla_rota', 'faltan_campos', 'sin_pdf', 'archivo_invalido', 'word_invalido'] as $reason) {
        expect(trans()->has('traspasos_motivos.'.$reason))->toBeTrue();
    }

    app()->setLocale('en');
    $quote = ($this->quote)(['modalidad' => 'B']);
    expect(Documents::fields($quote, $quote->payers->sole()))->toMatchArray(['servicio' => 'Gestión del traspaso con comprador identificado', 'cliente_parte' => 'Vendedor']);
});
