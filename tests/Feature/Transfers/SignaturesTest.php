<?php

declare(strict_types=1);

use App\Filament\Pages\SendForSignature;
use App\Filament\Resources\SignatureRequestResource\Pages\ViewSignatureRequest;
use App\Filament\Transfers\QuoteResource\Pages\EditQuote;
use App\Filament\Transfers\TransferResource\Pages\EditTransfer;
use App\Filament\Transfers\TransferResource\RelationManagers\SignaturesRelationManager;
use App\Intelligence\IntelligenceAccess;
use App\Models\Communication;
use App\Models\User;
use App\Signing\DocxPdf;
use App\Signing\FormTemplate;
use App\Signing\SignatureRequest;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use App\Signing\TemplateEditor;
use App\Transfers\Documents;
use App\Transfers\Models\Payer;
use App\Transfers\Models\Person;
use App\Transfers\Models\Quote;
use App\Transfers\Models\Tariff;
use App\Transfers\Models\Transfer;
use App\Transfers\Models\TransferSignature;
use App\Transfers\People;
use App\Transfers\PrivateSetup;
use App\Transfers\Quotes;
use App\Transfers\SignatureFollowUp;
use App\Transfers\Signatures;
use App\Transfers\Transfers;
use Filament\Facades\Filament;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Livewire\Livewire;
use Tests\Support\SharedQuote;
use Tests\Support\TransferDocx;
use Tests\Support\TransferTariff;

require_once __DIR__.'/../Intelligence/StudyHelpers.php';

// Every figure and every person here is invented, and nothing is ever sent: the provider is the simulated one.
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-03-10 11:00', 'Europe/Madrid')->utc());
    Http::preventStrayRequests();
    Storage::fake(config('firma.disk'));
    app()->setLocale('es');
    $this->soffice = (string) tempnam(sys_get_temp_dir(), 'soffice');
    file_put_contents($this->soffice, "#!/bin/sh\nprintf '%%PDF-1.4 fake' > documento.pdf\n");
    chmod($this->soffice, 0755);
    // The clock is stopped: a file just uploaded would look old and be deleted.
    config(['firma.driver' => 'simulado', 'clarto.documentacion.soffice' => $this->soffice, 'livewire.temporary_file_upload.cleanup' => false]);

    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->member = fn (string $role, ?Team $team = null): User => b4Role(User::factory()->create(['current_team_id' => ($team ?? $this->team)->id, 'locale' => 'es']), $team ?? $this->team, $role);
    $this->sales = ($this->member)('staff');
    $this->colleague = ($this->member)('staff');
    $this->manager = ($this->member)(IntelligenceAccess::MANAGER);
    $this->admin = ($this->member)('admin');
    $this->foreigner = ($this->member)('admin', $this->other);
    Tariff::query()->create(['team_id' => $this->team->id, 'valores' => TransferTariff::values()])->approve($this->admin, Carbon::parse('2027-01-01'));

    $this->tags = ['{{Firma CLIENTE;type=signature;role=CLIENTE;width=200;height=40}}', '{{Firma CLARTO;type=signature;role=CLARTO;width=200;height=40}}'];
    $this->install = function (string $status = 'activo'): void {
        $texts = ['{{#aviso_borrador}}{{aviso_borrador}}{{/aviso_borrador}} {{cliente_nombre}}', ...$this->tags];
        PrivateSetup::load($this->team->id, json_encode(['plantillas' => array_map(
            fn (string $tipo): array => ['clave' => 'traspaso-'.$tipo, 'nombre' => $tipo, 'docx' => base64_encode(TransferDocx::make($texts))], Documents::TYPES)]), $this->admin);
        FormTemplate::query()->where('key', 'like', 'traspaso-%')->update(['status' => $status]);
    };
    $this->client = fn (string $name): array => ['nombre' => $name, 'nif' => '00000000A', 'direccion' => 'Calle Alfa, 1', 'email' => 'cliente@example.test', 'telefono' => '600000001'];
    $this->draft = fn (array $entrada = [], array $datos = []): Quote => Quotes::save($this->team->id, $this->sales, [
        'entrada' => ['modalidad' => 'A', 'precio' => '30000', 'reparto' => ['tipo' => 'vendedor'], ...$entrada], 'negocio' => ['nombre' => 'Bar Ficticio', 'direccion' => 'Calle Gamma, 3'],
        'clientes' => ['vendedor' => ($this->client)('Vendedora Ficticia'), 'comprador' => ($this->client)('Comprador Ficticio')], ...$datos,
    ]);
    $this->quote = fn (array $entrada = [], array $datos = []): Quote => Quotes::issue(($this->draft)($entrada, $datos), $this->sales)->fresh();
    /** With the review for the same payer: two papers to sign. */
    $this->two = function (): Quote {
        $quote = ($this->draft)(['revision' => ['nivel' => 'focalizada', 'contrata' => 'vendedor']]);
        Quotes::checkConflict($quote, $this->sales, true, 'Comprobado');

        return Quotes::issue($quote, $this->sales)->fresh();
    };
    $this->send = fn (Quote $quote, string $tipo = 'encargo-vendedor', ?User $by = null): TransferSignature => Signatures::send($tipo, $quote->payers->sole(), $by ?? $this->manager);
    /** What the provider brings when it is finished with. */
    $this->ends = function (TransferSignature $signature, string $status = 'completada', ?Carbon $at = null): void {
        $request = $signature->request->fresh();
        if ($status === 'completada') {
            $request->signers()->update(['status' => 'firmado', 'signed_at' => $at ?? now()]);
        }
        $request->forceFill(['status' => $status, 'completed_at' => $status === 'completada' ? ($at ?? now()) : null])->save();
    };
    $this->history = fn (Quote|Transfer $of): array => array_column($of->fresh()->historial, 'que');
    $this->bells = fn (User $user): array => DB::table('notifications')->where('notifiable_id', $user->id)->orderBy('created_at')->pluck('data')->map(fn (string $data): string => json_decode($data, true)['title'])->all();
    $this->scan = function (): string {
        Storage::disk(config('firma.disk'))->put($path = Signatures::SCANS.'/'.fake()->uuid().'.pdf', '%PDF-1.4 scan');

        return $path;
    };
    $this->pdf = fn (): UploadedFile => UploadedFile::fake()->createWithContent('firmado.pdf', "%PDF-1.4\n%%EOF\n");
    $this->file = fn (array $datos = []): Transfer => Transfers::save($this->team->id, $this->sales, ['nombre' => 'Bar Ficticio', 'actividad' => 'Hostelería', 'direccion' => 'Calle Gamma, 3', 'municipio' => 'Sagunto', ...$datos]);
    $this->person = fn (Transfer $transfer, string $rol, string $name = 'Ana Ficticia'): Person => People::save($transfer, $this->sales, ['rol' => $rol, 'party_id' => Party::query()->create([
        'team_id' => $this->team->id, 'created_by' => $this->admin->id, 'name' => $name, 'type' => 'vendor', 'email' => 'ana@example.test', 'phone' => '600000002', 'metadata' => ['nif' => '00000000B', 'direccion' => 'Avenida Beta, 2'],
    ])->id]);
    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->team);
    };
    $this->refusal = fn (Closure $do): ?string => TransferTariff::refusal($do);
});

afterEach(function () {
    Carbon::setTestNow();
    @unlink($this->soffice);
});

it('sends every kind of paper a payer signs, to them and to the company', function () {
    ($this->install)();
    $plain = ($this->quote)();
    $buyer = ($this->quote)(['modalidad' => 'B', 'reparto' => ['tipo' => 'comprador']]);
    $review = ($this->quote)(['modalidad' => null, 'precio' => null, 'revision' => ['nivel' => 'focalizada', 'contrata' => 'comprador']]);
    $change = Quotes::issue(Quotes::revise(($this->quote)(), $this->sales, 'Cambio'), $this->sales)->fresh();
    $shared = SharedQuote::make(($this->quote)());
    $shared->payers->each(fn (Payer $payer) => $payer->update(['cliente' => ($this->client)($payer->cliente['nombre'])]));
    $cases = ['encargo-vendedor' => $plain, 'encargo-comprador' => $buyer, 'anexo-revision' => $review, 'modificacion' => $change, 'anexo-reparto' => $shared];
    expect(array_keys($cases))->toEqualCanonicalizing(array_values(array_diff(Documents::TYPES, Documents::PERSONAL, Documents::UNSIGNED)));

    foreach ($cases as $tipo => $quote) {
        $signature = Signatures::send($tipo, $quote->payers->first(), $this->manager);
        $request = $signature->request;
        expect($request->only(['team_id', 'template_key', 'status', 'driver', 'property_id', 'party_id', 'created_by']))->toBe(
            ['team_id' => $this->team->id, 'template_key' => 'traspaso-'.$tipo, 'status' => 'enviada', 'driver' => 'simulado', 'property_id' => null, 'party_id' => null, 'created_by' => $this->manager->id])
            ->and($request->title)->toBe(__('traspasos_documentos.tipos.'.$tipo).' · '.$quote->referencia)
            ->and($request->expires_at->toDateString())->toBe('2027-04-09')
            ->and($request->signers->map->only(['role', 'provider_role', 'require_phone_2fa'])->all())->toBe([
                ['role' => 'cliente', 'provider_role' => 'CLIENTE', 'require_phone_2fa' => true], ['role' => 'clarto', 'provider_role' => 'CLARTO', 'require_phone_2fa' => false]])
            ->and($signature->only(['tipo', 'quote_id', 'payer_id', 'person_id', 'enviado_por']))->toBe(
                ['tipo' => $tipo, 'quote_id' => $quote->id, 'payer_id' => $quote->payers->first()->id, 'person_id' => null, 'enviado_por' => $this->manager->id])
            ->and(($this->history)($quote))->toContain('firma_enviada');
    }
    expect(($this->refusal)(fn () => ($this->send)($plain, 'presupuesto')))->toBe('traspasos_firma.motivos.no_se_firma')
        ->and(($this->refusal)(fn () => ($this->send)($plain, 'encargo-comprador')))->toBe('documento_no_disponible');
})->skipOnWindows();

it('has it signed by whoever represents the client', function () {
    ($this->install)();
    $quote = ($this->quote)();
    $payer = $quote->payers->sole();
    $payer->update(['cliente' => [...$payer->cliente, 'representante' => 'Rosa Inventada']]);
    expect(($this->send)($quote->fresh())->request->signers->first()->name)->toBe('Rosa Inventada');
})->skipOnWindows();

it('does not send a draft, nor without what signing needs, nor out of time', function () {
    ($this->install)('borrador');
    $quote = ($this->quote)();
    $payer = $quote->payers->sole();
    expect(($this->refusal)(fn () => ($this->send)($quote)))->toBe('traspasos_firma.motivos.plantilla_borrador');

    ($this->install)();
    $payer->update(['cliente' => [...$payer->cliente, 'telefono' => null]]);
    expect(($this->refusal)(fn () => ($this->send)($quote->fresh())))->toBe('traspasos_firma.motivos.sin_correo_o_movil');
    $payer->update(['cliente' => [...($this->client)('Vendedora Ficticia'), 'nif' => null]]);
    expect(($this->refusal)(fn () => ($this->send)($quote->fresh())))->toBe('faltan_campos');
    $payer->update(['cliente' => ($this->client)('Vendedora Ficticia')]);
    $this->travelTo(Carbon::parse('2027-04-10 09:00', 'Europe/Madrid'));
    expect(($this->refusal)(fn () => ($this->send)($quote->fresh())))->toBe('caducado')->and(SignatureRequest::query()->count())->toBe(0);
})->skipOnWindows();

it('makes one request however many times it is pressed', function () {
    ($this->install)();
    $quote = ($this->quote)();
    $payer = $quote->payers->sole();
    // The other click is still at it.
    $turn = Cache::lock('firma-traspaso:'.$payer->getTable().':'.$payer->id.':encargo-vendedor', 60);
    $turn->get();
    expect(($this->refusal)(fn () => ($this->send)($quote)))->toBe('traspasos_firma.motivos.en_curso')->and(SignatureRequest::query()->count())->toBe(0);
    $turn->release();

    $first = ($this->send)($quote);
    expect(($this->refusal)(fn () => ($this->send)($quote)))->toBe('traspasos_firma.motivos.ya_enviado')->and(SignatureRequest::query()->count())->toBe(1);
    ($this->ends)($first, 'rechazada');
    ($this->send)($quote);
    expect(TransferSignature::query()->count())->toBe(2)->and(Signatures::state(Signatures::ofQuote($quote)->sole()))->toBe('enviado');
})->skipOnWindows();

it('can be tried again when the provider or the PDF fails', function () {
    ($this->install)();
    $quote = ($this->quote)();
    config(['clarto.documentacion.soffice' => 'no-such-program']);
    expect(($this->refusal)(fn () => ($this->send)($quote)))->toBe('traspasos_firma.motivos.no_hecho')->and(TransferSignature::query()->count())->toBe(0);
    config(['clarto.documentacion.soffice' => $this->soffice]);
    expect(($this->refusal)(fn () => ($this->send)($quote)))->toBeNull();
})->skipOnWindows();

it('accepts for the payer once everything is signed, only once however many times it is told', function () {
    ($this->install)();
    $quote = ($this->two)();
    $payer = $quote->payers->sole();
    expect(Documents::signable($quote, $payer))->toBe(['encargo-vendedor', 'anexo-revision']);
    $letter = ($this->send)($quote);
    $annex = ($this->send)($quote, 'anexo-revision');

    // Half signed by one, all of one paper signed: nothing yet.
    $letter->request->signers()->where('role', 'cliente')->update(['status' => 'firmado']);
    $letter->request->fresh()->forceFill(['status' => 'en_curso'])->save();
    ($this->ends)($letter);
    expect($quote->fresh()->estado)->toBe('emitido')->and($payer->fresh()->aceptado_at)->toBeNull();

    ($this->ends)($annex);
    $accepted = $quote->fresh();
    expect($accepted->estado)->toBe('aceptado')->and($payer->fresh()->only(['aceptado_por', 'aceptacion_nota']))->toBe(['aceptado_por' => null, 'aceptacion_nota' => __('traspasos_firma.por_firma')]);
    $lines = $accepted->historial;

    // Again, late and out of order.
    $this->travel(1)->hours();
    foreach ([$annex, $letter, $annex] as $signature) {
        Signing::make()->reconcile($signature->request->fresh());
        SignatureFollowUp::changed($signature->request->fresh());
    }
    expect($quote->fresh()->historial)->toBe($lines)->and(array_count_values(($this->history)($quote)))->toMatchArray(['aceptado_pagador' => 1, 'aceptado' => 1, 'firma_firmado' => 2])
        ->and(($this->bells)($this->sales))->toHaveCount(2)->and(($this->bells)($this->colleague))->toBe([]);
})->skipOnWindows();

it('leaves alone whoever had already accepted by hand', function () {
    ($this->install)();
    $quote = ($this->quote)();
    $signature = ($this->send)($quote);
    Quotes::accept($quote->payers->sole(), $this->sales, 'Por correo');
    ($this->ends)($signature);
    expect(Payer::query()->sole()->only(['aceptado_por', 'aceptacion_nota']))->toBe(['aceptado_por' => $this->sales->id, 'aceptacion_nota' => 'Por correo'])
        ->and(($this->history)($quote))->not->toContain('firma_sin_aceptar');
})->skipOnWindows();

it('accepts nothing that the signatures kept do not say', function () {
    $quote = ($this->quote)();
    expect(Quotes::acceptSigned($quote->payers->sole()))->toBeFalse()->and($quote->fresh()->estado)->toBe('emitido');
});

it('tells whoever carries it, and accepts nothing, when it is declined, expires or is cancelled', function (string $status, string $state) {
    ($this->install)();
    $quote = ($this->quote)();
    $signature = ($this->send)($quote);
    if ($status === 'anulada') {
        $this->actingAs($this->manager);
        Signatures::cancel($signature, $this->manager);
        expect(($this->refusal)(fn () => Signatures::cancel($signature, $this->manager)))->toBe('traspasos_firma.motivos.no_hecho');
    } else {
        $signature->request->signers()->first()->forceFill(['decline_reason' => $status === 'rechazada' ? 'No me convence' : null])->save();
        ($this->ends)($signature, $status);
        ($this->ends)($signature, $status);
    }
    $line = collect($quote->fresh()->historial)->where('que', 'firma_'.$state)->sole();
    expect($quote->fresh()->estado)->toBe('emitido')->and(Payer::query()->sole()->aceptado_at)->toBeNull()
        ->and($line['datos']['motivo'] ?? null)->toBe($status === 'rechazada' ? 'No me convence' : null)->and($line['user_id'])->toBe($status === 'anulada' ? $this->manager->id : null)
        ->and(($this->bells)($this->sales))->toBe([__('traspasos_firma.campana.'.$state, ['documento' => 'Hoja de encargo del vendedor', 'referencia' => $quote->referencia])]);
})->with([['rechazada', 'rechazado'], ['caducada', 'caducado'], ['anulada', 'anulado']])->skipOnWindows();

it('does not accept a quote that was replaced, rejected or out of date before it was signed', function (string $how, string $reason) {
    ($this->install)();
    $quote = ($this->quote)();
    $signature = ($this->send)($quote);
    match ($how) {
        'sustituido' => Quotes::issue(Quotes::revise($quote, $this->sales, 'Cambio'), $this->sales),
        'rechazado' => Quotes::reject($quote, $this->sales, 'Ya no'),
        default => $this->travelTo(Carbon::parse('2027-04-10 09:00', 'Europe/Madrid')),
    };
    // What no longer counts stops being signable by itself; should the provider have it signed all the same, nothing is accepted.
    expect($signature->request->fresh()->status)->toBe($how === 'caducado' ? 'enviada' : 'anulada');
    ($this->ends)($signature);
    ($this->ends)($signature);
    $line = collect($quote->fresh()->historial)->where('que', 'firma_sin_aceptar')->sole();
    expect($quote->fresh()->estado)->toBe($how === 'caducado' ? 'emitido' : $how)->and(Payer::query()->whereNotNull('aceptado_at')->count())->toBe(0)
        ->and($line['datos']['motivo'])->toBe(__('traspasos_motivos.'.$reason))->and(($this->bells)($this->sales))->toHaveCount($how === 'caducado' ? 1 : 2);
})->with([['sustituido', 'ya_sustituido'], ['rechazado', 'no_emitido'], ['caducado', 'caducado']])->skipOnWindows();

it('accepts what was signed in time, though the news of it comes later', function () {
    ($this->install)();
    $quote = ($this->quote)();
    $signature = ($this->send)($quote);
    $this->travelTo(Carbon::parse('2027-04-12 09:00', 'Europe/Madrid'));
    ($this->ends)($signature, at: Carbon::parse('2027-04-09 20:00', 'Europe/Madrid')->utc());
    expect($quote->fresh()->estado)->toBe('aceptado');
})->skipOnWindows();

it('goes on offering to cancel what the provider could not, and never cancels what has just been signed', function () {
    ($this->install)();
    $quote = ($this->quote)();
    $signature = ($this->send)($quote);
    // Until the last minute of that day in Madrid.
    expect($signature->request->expires_at->timezone('Europe/Madrid')->format('Y-m-d H:i'))->toBe($quote->valido_hasta->toDateString().' 23:59');
    Quotes::reject($quote, $this->sales, 'Ya no');
    $signature->request->fresh()->forceFill(['status' => 'enviada'])->save();   // as if it had failed
    ($this->as)($this->manager);
    Livewire::test(EditQuote::class, ['record' => $quote->getRouteKey()])->assertSee(__('traspasos_firma.ayudas.sigue_viva', ['documento' => 'Hoja de encargo del vendedor']))
        ->callAction('anularFirma', arguments: ['firma' => $signature->id]);
    expect($signature->request->fresh()->status)->toBe('anulada');

    $old = ($this->send)(($this->quote)())->request;
    $old->fresh()->forceFill(['status' => 'completada'])->save();
    expect(fn () => Signing::make()->cancel($old))->toThrow(SigningFailed::class)->and($old->fresh()->status)->toBe('completada');
})->skipOnWindows();

it('never stops the reconciliation of the others', function () {
    $request = SignatureRequest::query()->create(['team_id' => $this->team->id, 'title' => 'Suelta', 'driver' => 'simulado', 'template_key' => 'traspaso-encargo-vendedor']);
    $request->forceFill(['status' => 'completada'])->save();   // of nobody
    ($this->install)();
    $signature = ($this->send)(($this->quote)());
    DB::listen(function ($query): void {
        throw_if(str_contains($query->sql, 'clarto_transfer_signatures'), new RuntimeException('Fallo inventado'));
    });
    ($this->ends)($signature);
    expect($signature->request->fresh()->status)->toBe('completada');
})->skipOnWindows();

it('needs the permission to sign, in that company, whatever calls it', function () {
    ($this->install)();
    $quote = ($this->quote)();
    $payer = $quote->payers->sole();
    foreach ([$this->sales, $this->colleague, $this->foreigner] as $user) {
        expect(($this->refusal)(fn () => Signatures::send('encargo-vendedor', $payer, $user)))->toBe('sin_permiso')
            ->and(($this->refusal)(fn () => Signatures::paper('encargo-vendedor', $payer, $user, ($this->scan)(), 'x.pdf', now())))->toBe('sin_permiso');
    }
    expect(SignatureRequest::query()->count())->toBe(0)->and(Storage::disk(config('firma.disk'))->allFiles(Signatures::SCANS))->toBe([]);

    $signature = ($this->send)($quote);
    foreach ([$this->sales, $this->colleague, $this->foreigner] as $user) {
        expect(($this->refusal)(fn () => Signatures::cancel($signature, $user)))->toBe('sin_permiso')->and(($this->refusal)(fn () => Signatures::deliver($signature, $user, 'email')))->toBe('sin_permiso');
    }
    // Simulated, there is no link to send.
    expect(($this->refusal)(fn () => Signatures::deliver($signature, $this->manager, 'email')))->toBe('traspasos_firma.motivos.sin_enlace');
})->skipOnWindows();

it('shows how it stands, the signed paper and its evidence only to whoever sees the quote', function () {
    ($this->install)();
    $quote = ($this->quote)();
    $signature = ($this->send)($quote);
    ($this->ends)($signature);
    foreach (['firmado', 'auditoria'] as $kind) {
        Storage::disk(config('firma.disk'))->put($path = 'firma/firmados/'.$kind.'.pdf', '%PDF');
        $signature->request->documents()->create(['kind' => $kind, 'name' => $kind, 'path' => $path, 'sha256' => str_repeat('0', 64), 'size' => 4]);
    }
    foreach (['firmado', 'auditoria'] as $kind) {
        foreach ([$this->colleague, $this->foreigner] as $user) {
            expect(($this->refusal)(fn () => Signatures::download($signature->fresh(), $user, $kind)))->toBe('sin_permiso');
        }
        foreach ([$this->sales, $this->manager, $this->admin] as $user) {
            expect(Signatures::download($signature->fresh(), $user, $kind)->headers->get('content-disposition'))->toContain($kind.'-'.$quote->referencia.'-encargo-vendedor.pdf');
        }
    }
    expect(($this->refusal)(fn () => Signatures::download($signature->fresh(), $this->sales, 'papel')))->toBe('traspasos_firma.motivos.sin_archivo')
        ->and(Signatures::visible($this->colleague, $this->team->id)->count())->toBe(0)->and(Signatures::visible($this->foreigner, $this->team->id)->count())->toBe(0)
        ->and(Signatures::visible($this->foreigner, $this->other->id)->count())->toBe(0)->and(Signatures::visible($this->sales, $this->team->id)->count())->toBe(1);

    // By the number of the signature of another quote, from the screen of one of their own.
    $own = Quotes::save($this->team->id, $this->colleague, ['entrada' => ['modalidad' => 'A', 'precio' => '30000'], 'negocio' => ['nombre' => 'Otro']]);
    ($this->as)($this->colleague);
    Livewire::test(EditQuote::class, ['record' => $own->getRouteKey()])->call('firmado', $signature->id, 'firmado')->assertNotFound();
})->skipOnWindows();

it('files what was signed on paper, that counts as signed', function () {
    ($this->install)();
    $quote = ($this->quote)();
    $payer = $quote->payers->sole();
    $sent = ($this->send)($quote);
    $this->actingAs($this->manager);
    expect(($this->refusal)(fn () => Signatures::paper('encargo-vendedor', $payer, $this->manager, ($this->scan)(), 'x.pdf', now()->addDay())))->toBe('traspasos_firma.motivos.fecha_futura')
        ->and(($this->refusal)(fn () => Signatures::paper('encargo-vendedor', $payer, $this->manager, ($this->scan)(), 'x.pdf', now()->subYear())))->toBe('traspasos_firma.motivos.fecha_anterior');
    $path = ($this->scan)();
    $filed = Signatures::paper('encargo-vendedor', $payer, $this->manager, $path, 'firmado.pdf', now());
    expect($filed->is($sent))->toBeTrue()->and(SignatureRequest::query()->sole()->status)->toBe('completada')->and($quote->fresh()->estado)->toBe('aceptado')
        ->and(collect($quote->fresh()->historial)->where('que', 'firma_firmado')->sole()['user_id'])->toBe($this->manager->id)
        // Not again, not with a file that is already of another paper, nor with any other of the disk.
        ->and(($this->refusal)(fn () => Signatures::paper('encargo-vendedor', $payer, $this->manager, ($this->scan)(), 'x.pdf', now())))->toBe('traspasos_firma.motivos.ya_firmado')
        ->and(($this->refusal)(fn () => Signatures::paper('encargo-vendedor', $payer, $this->manager, $path, 'x.pdf', now())))->toBe('datos_no_validos')
        ->and(($this->refusal)(fn () => Signatures::paper('encargo-vendedor', $payer, $this->manager, 'firma/plantillas/x.docx', 'x.pdf', now())))->toBe('datos_no_validos')
        ->and(Storage::disk(config('firma.disk'))->allFiles(Signatures::SCANS))->toBe([$path]);
})->skipOnWindows();

it('files the paper of a person, who can then not be taken out, and leaves nothing behind when it fails', function () {
    ($this->install)();
    $transfer = ($this->file)();
    $buyer = ($this->person)($transfer, 'interesado');
    $file = fn (?string $path = null, string $tipo = 'confidencialidad'): TransferSignature => Signatures::paper($tipo, $buyer, $this->manager, $path ?? ($this->scan)(), 'x.pdf', now());

    Storage::disk(config('firma.disk'))->put($bad = Signatures::SCANS.'/malo.pdf', 'no es un pdf');
    expect(($this->refusal)(fn () => $file($bad)))->toBe('traspasos_firma.motivos.no_hecho')->and(($this->refusal)(fn () => $file(null, 'acta-entrega')))->toBe('traspasos_firma.motivos.no_corresponde')
        ->and(($this->refusal)(fn () => $file(null, 'solicitud-documentacion')))->toBe('traspasos_firma.motivos.no_se_firma')
        ->and(TransferSignature::query()->count())->toBe(0)->and(SignatureRequest::query()->count())->toBe(0)->and(DB::table('clarto_signature_signers')->count())->toBe(0);

    $signature = $file();
    $request = $signature->request;
    // Whoever signs it does not know which business it is yet, nor do the notices of the signatures say it.
    expect($request->title)->toBe('Acuerdo de confidencialidad · '.$transfer->referencia)->and(json_encode([$request->title, $request->values, $request->signers], JSON_UNESCAPED_UNICODE))->not->toContain('Bar Ficticio')->not->toContain('Gamma')
        ->and(($this->history)($transfer))->toContain('firma_firmado')
        ->and(($this->refusal)(fn () => People::remove($transfer->fresh(), $this->sales, $buyer)))->toBe('traspasos_participantes.motivos.con_firmas');
    $gone = ($this->person)($transfer->fresh(), 'comprador', 'Eva Ficticia');
    People::remove($transfer->fresh(), $this->sales, $gone);
    expect(fn () => Signatures::paper('acta-entrega', $gone, $this->manager, ($this->scan)(), 'x.pdf', now()))->toThrow(ModelNotFoundException::class);
})->skipOnWindows();

it('writes to the client, when somebody asks for it, only what the paper is and its link', function () {
    Mail::fake();
    ($this->install)();
    $quote = ($this->quote)();
    $signature = ($this->send)($quote);
    expect(Communication::query()->count())->toBe(0);
    $signature->request->signers()->first()->forceFill(['sign_url' => 'https://firma.example.test/s/abc'])->save();
    $this->actingAs($this->manager);
    expect(($this->refusal)(fn () => Signatures::deliver($signature->fresh(), $this->manager, 'email')))->toBe('traspasos_firma.motivos.sin_contacto');

    $quote->payers->sole()->update(['party_id' => Party::query()->create(['team_id' => $this->team->id, 'created_by' => $this->admin->id, 'name' => 'Vendedora Ficticia', 'type' => 'vendor'])->id]);
    app()->setLocale('en');
    expect(Signatures::deliver($signature->fresh(), $this->manager, 'email'))->toBeTrue();
    $sent = Communication::query()->sole();
    expect($sent->email)->toBe('cliente@example.test')->and($sent->subject)->toBe('Tu documento para firmar: Hoja de encargo del vendedor')
        ->and($sent->body)->toStartWith('Hola, Vendedora Ficticia')->toEndWith('https://firma.example.test/s/abc')->not->toContain('Bar Ficticio')->not->toContain('Gamma');
})->skipOnWindows();

it('does it all from the screens of «Traspasos», for whoever may', function () {
    ($this->install)();
    $quote = ($this->quote)();
    $payer = $quote->payers->sole();
    $arguments = ['pagador' => $payer->id, 'tipo' => 'encargo-vendedor'];
    ($this->as)($this->sales);
    Livewire::test(EditQuote::class, ['record' => $quote->getRouteKey()])->assertSee(__('traspasos_firma.estados.pendiente'))->assertDontSee(__('traspasos_firma.acciones.firmar'))
        ->assertActionHidden('firmar')->assertActionHidden('papel');

    ($this->as)($this->manager);
    Livewire::test(EditQuote::class, ['record' => $quote->getRouteKey()])->assertSee(__('traspasos_firma.acciones.firmar'))->callAction('firmar', arguments: $arguments)->assertNotified(__('traspasos_firma.hecho.firmar'));
    $signature = TransferSignature::query()->sole();
    Livewire::test(EditQuote::class, ['record' => $quote->getRouteKey()])->assertSee(__('traspasos_firma.estados.enviado'))->assertDontSee(__('traspasos_firma.acciones.firmar'))
        ->callAction('enlace', ['canal' => 'email'], ['firma' => $signature->id])->assertNotified(__('traspasos_firma.motivos.sin_enlace'));
    Livewire::test(EditQuote::class, ['record' => $quote->getRouteKey()])->callAction('anularFirma', arguments: ['firma' => $signature->id])->assertNotified(__('traspasos_firma.hecho.anularFirma'));
    expect($signature->request->fresh()->status)->toBe('anulada');
    Livewire::test(EditQuote::class, ['record' => $quote->getRouteKey()])
        ->mountAction('papel', $arguments)->assertSet('mountedActions.0.data.firmado_el', '2027-03-10')->set('mountedActions.0.data.archivo', ($this->pdf)())->callMountedAction()->assertHasNoFormErrors()->assertNotified(__('traspasos_firma.hecho.papel'));
    expect($quote->fresh()->estado)->toBe('aceptado');
    Livewire::test(EditQuote::class, ['record' => $quote->getRouteKey()])->assertSee(__('traspasos_firma.archivos.papel'))->call('firmado', TransferSignature::query()->latest('id')->value('id'), 'papel')->assertFileDownloaded();
})->skipOnWindows();

it('changes the text of a paper for one client, that is what is sent, and only while it is not', function () {
    ($this->install)();
    $quote = ($this->quote)();
    $payer = $quote->payers->sole();
    $template = Documents::toRead('encargo-vendedor', $payer)[0];
    $read = TemplateEditor::read($template, 'es');
    $says = fn (string $text): string => (string) json_encode(['sha' => $read['sha'], 'parrafo' => [0 => $text]]);
    foreach ([$this->sales, $this->colleague, $this->foreigner] as $user) {
        expect(($this->refusal)(fn () => Signatures::write('encargo-vendedor', $payer, $user, $says('Pactado'))))->toBe('sin_permiso');
    }
    expect(($this->refusal)(fn () => Signatures::write('presupuesto', $payer, $this->manager, $says('Pactado'))))->toBe('traspasos_firma.motivos.no_se_firma')
        ->and(($this->refusal)(fn () => Signatures::write('encargo-vendedor', $payer, $this->manager, null)))->toBe('traspasos_firma.motivos.no_hecho')
        ->and(($this->refusal)(fn () => Signatures::write('encargo-vendedor', $payer, $this->manager, $says('{{Firma otra;type=signature;role=OTRA}}'))))->toBe('traspasos_firma.motivos.no_hecho');

    ($this->as)($this->manager);
    Livewire::test(EditQuote::class, ['record' => $quote->getRouteKey()])->assertSee(__('traspasos_firma.acciones.texto'))
        ->callAction('texto', ['contrato' => $says('Pactado con {{cliente_nombre}}')], ['pagador' => $payer->id, 'tipo' => 'encargo-vendedor'])->assertNotified(__('traspasos_firma.hecho.texto'));
    expect($payer->fresh()->textos['encargo-vendedor']['parrafo'])->toBe([0 => 'Pactado con {{cliente_nombre}}'])->and(($this->history)($quote))->toContain('texto_cambiado')
        ->and(DocxPdf::text(Documents::docx('encargo-vendedor', $payer->fresh())['docx']))->toContain('Pactado con Vendedora Ficticia')->and(TemplateEditor::read($template->fresh(), 'es'))->toBe($read);
    $signature = ($this->send)($quote->fresh());
    expect($signature->request->template_snapshot['texto']['parrafo'])->toBe([0 => 'Pactado con {{cliente_nombre}}'])
        ->and(($this->refusal)(fn () => Signatures::write('encargo-vendedor', $payer, $this->manager, null)))->toBe('traspasos_firma.motivos.ya_enviado');

    // The papers of a person, from the file of the transfer.
    $transfer = ($this->file)();
    $buyer = ($this->person)($transfer->fresh(), 'comprador');
    $sha = TemplateEditor::read(Documents::toRead('confidencialidad', $buyer)[0], 'es')['sha'];
    Livewire::test(SignaturesRelationManager::class, ['ownerRecord' => $transfer->fresh(), 'pageClass' => EditTransfer::class])->mountTableAction('texto')->set('mountedActions.0.data.de', $buyer->id.':confidencialidad')
        ->set('mountedActions.0.data.contrato', json_encode(['sha' => $sha, 'parrafo' => [0 => 'Reserva pactada']]))->callMountedAction()->assertHasNoFormErrors()->assertNotified(__('traspasos_firma.hecho.texto'));
    expect($buyer->fresh()->textos['confidencialidad']['parrafo'])->toBe([0 => 'Reserva pactada'])->and(($this->history)($transfer))->toContain('texto_cambiado');
})->skipOnWindows();

it('lists in the file of the transfer what is of its quotes and its people, and makes and files the papers of these', function () {
    ($this->install)();
    $transfer = ($this->file)();
    $quote = ($this->quote)([], ['transfer_id' => $transfer->id]);
    $sent = ($this->send)($quote);
    $hidden = ($this->quote)([], ['transfer_id' => $transfer->id]);
    $hidden->forceFill(['user_id' => $this->colleague->id])->save();
    $notTheirs = ($this->send)($hidden->fresh());
    $buyer = ($this->person)($transfer->fresh(), 'comprador');
    $tab = fn () => Livewire::test(SignaturesRelationManager::class, ['ownerRecord' => $transfer->fresh(), 'pageClass' => EditTransfer::class]);

    ($this->as)($this->sales);
    $tab()->assertCanSeeTableRecords([$sent])->assertCanNotSeeTableRecords([$notTheirs])->assertTableActionHidden('archivar')->assertTableActionVisible('descargar')
        ->callTableAction('descargar', data: ['de' => $buyer->id.':confidencialidad'])->assertFileDownloaded($transfer->referencia.'-confidencialidad-ana-ficticia.pdf');
    ($this->as)($this->manager);
    $tab()->assertCanSeeTableRecords([$sent, $notTheirs])
        ->mountTableAction('archivar')->set('mountedActions.0.data.de', $buyer->id.':acta-entrega')->set('mountedActions.0.data.archivo', ($this->pdf)())->callMountedAction()->assertHasNoFormErrors()->assertNotified(__('traspasos_firma.hecho.papel'));
    expect(TransferSignature::query()->where('person_id', $buyer->id)->sole()->tipo)->toBe('acta-entrega');
})->skipOnWindows();

it('gives what was sent to the file of the business when its quote gets one, of whoever carries it', function () {
    ($this->install)();
    $quote = ($this->quote)();
    $signature = ($this->send)($quote);
    $transfer = Transfers::fromQuote($quote->fresh(), $this->sales);
    expect($signature->fresh()->transfer_id)->toBe($transfer->id);

    $made = Quotes::save($this->team->id, $this->manager, ['transfer_id' => $transfer->id, 'entrada' => ['modalidad' => 'A', 'precio' => '30000'], 'negocio' => ['nombre' => 'Bar Ficticio']]);
    expect($made->user_id)->toBe($this->sales->id);
    Quotes::save($this->team->id, $this->manager, ['entrada' => ['modalidad' => 'A', 'precio' => '40000']], $made);
    expect($made->fresh()->user_id)->toBe($this->sales->id)
        ->and(Quotes::save($this->team->id, $this->manager, ['entrada' => ['modalidad' => 'A', 'precio' => '30000']])->user_id)->toBe($this->manager->id);
})->skipOnWindows();

it('is not corrected nor copied from the general screens of the signatures', function () {
    ($this->install)();
    $request = ($this->send)(($this->quote)())->request;
    config(['app.admin_emails' => [$this->admin->email]]);
    ($this->as)($this->admin);
    Livewire::test(ViewSignatureRequest::class, ['record' => $request->getRouteKey()])->assertOk()->assertActionHidden('again')->assertActionVisible('cancel');
    $page = Livewire::withQueryParams(['copia' => $request->id])->test(SendForSignature::class);
    expect($page->get('data.template_id'))->toBeNull()->and($page->get('data.values'))->toBe([]);
})->skipOnWindows();

it('says the same things in Spanish, English and Turkish', function () {
    $keys = fn (string $locale): array => array_keys(Arr::dot(require lang_path($locale.'/traspasos_firma.php')));
    expect($keys('en'))->toBe($keys('es'))->and($keys('tr'))->toBe($keys('es'))
        ->and(array_keys(__('traspasos_firma.estados')))->toEqualCanonicalizing(array_values(array_unique(Signatures::STATES)))
        ->and(array_keys(__('traspasos_firma.archivos')))->toBe(Signatures::FILES)
        ->and(array_keys(Signatures::STATES))->toEqualCanonicalizing(array_keys(SignatureRequest::STATUSES));
});
