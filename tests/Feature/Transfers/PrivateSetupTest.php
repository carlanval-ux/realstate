<?php

declare(strict_types=1);

use App\Models\User;
use App\Signing\FormTemplate;
use App\Transfers\Models\Tariff;
use App\Transfers\PrivateSetup;
use App\Transfers\TransferException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Liberu\Foundation\Organizations\Models\Team;
use Tests\Support\TransferDocx;
use Tests\Support\TransferTariff;

/** The panel brings templates of its own.
 *
 * @return Builder<FormTemplate>
 */
function ourTemplates(): Builder
{
    return FormTemplate::query()->where('key', 'like', 'traspaso-%');
}

beforeEach(function () {
    Storage::fake(config('firma.disk'));
    $this->user = User::factory()->create();
    $this->team = Team::factory()->create(['user_id' => $this->user->id, 'personal_team' => false]);
    $this->template = fn (string $docx, array $more = []): array => ['clave' => 'traspaso-presupuesto', 'nombre' => 'Presupuesto', 'docx' => base64_encode($docx), 'fields' => [['key' => 'cliente_nombre', 'label' => 'Cliente', 'required' => true]], ...$more];
    $this->load = fn (array $data): array => PrivateSetup::load($this->team->id, json_encode($data), $this->user);
});

it('brings in the fee schedule and the templates as drafts, and the same file twice adds nothing', function () {
    $file = ['tarifa' => TransferTariff::values(), 'vigente_desde' => '2027-04-01', 'plantillas' => [($this->template)(TransferDocx::make(['Hola {{cliente_nombre}}']))]];
    $made = ($this->load)($file);

    $tariff = Tariff::query()->sole();
    expect($made)->toBe(['tarifa' => $tariff->id, 'plantillas' => 1])
        ->and($tariff->only(['team_id', 'version', 'estado', 'creado_por', 'aprobado_por']))->toBe(['team_id' => $this->team->id, 'version' => 1, 'estado' => 'borrador', 'creado_por' => $this->user->id, 'aprobado_por' => null])
        ->and($tariff->vigente_desde->toDateString())->toBe('2027-04-01')
        ->and($tariff->valores)->toEqual(TransferTariff::values());

    $template = ourTemplates()->sole();
    expect($template->only(['key', 'version', 'name', 'status', 'source']))->toBe(['key' => 'traspaso-presupuesto', 'version' => 1, 'name' => 'Presupuesto', 'status' => 'borrador', 'source' => 'docx'])
        ->and($template->fields[0])->toMatchArray(['key' => 'cliente_nombre', 'label' => 'Cliente', 'required' => true])
        ->and(array_column($template->roles, 'key'))->toBe(['cliente', 'clarto']);
    Storage::disk(config('firma.disk'))->assertExists($template->pdf_path);

    expect(($this->load)($file))->toBe(['tarifa' => null, 'plantillas' => 0])
        ->and(Tariff::query()->count())->toBe(1)->and(ourTemplates()->count())->toBe(1);
});

it('makes what has changed the next version, without touching the one in use', function () {
    $first = ($this->load)(['tarifa' => TransferTariff::values(), 'plantillas' => [($this->template)(TransferDocx::make(['Uno']))]])['tarifa'];
    Tariff::query()->find($first)->approve($this->user, now());
    ourTemplates()->update(['status' => 'activo']);

    $second = ($this->load)(['tarifa' => [...TransferTariff::values(), 'vigencia_dias' => 12], 'plantillas' => [($this->template)(TransferDocx::make(['Dos']))]]);
    expect($second['plantillas'])->toBe(1)
        ->and(Tariff::query()->find($second['tarifa'])->only(['version', 'estado', 'anterior_id']))->toBe(['version' => 2, 'estado' => 'borrador', 'anterior_id' => $first])
        ->and(Tariff::query()->find($first)->estado)->toBe('aprobada')
        ->and(ourTemplates()->orderBy('version')->pluck('status', 'version')->all())->toBe([1 => 'activo', 2 => 'borrador']);

    $other = Team::factory()->create(['user_id' => $this->user->id]);
    expect(PrivateSetup::load($other->id, json_encode(['tarifa' => TransferTariff::values()]), $this->user)['tarifa'])->not->toBeNull();
});

it('refuses a file that is not what it should be, and then keeps nothing of it', function (Closure $file) {
    $json = $file->call($this);
    expect(fn () => PrivateSetup::load($this->team->id, is_string($json) ? $json : json_encode($json), $this->user))->toThrow(TransferException::class)
        ->and(Tariff::query()->count())->toBe(0)->and(ourTemplates()->count())->toBe(0)
        ->and(Storage::disk(config('firma.disk'))->allFiles())->toBe([]);
})->with([
    'not JSON' => [fn () => 'hola'],
    'nothing inside' => [fn () => ['tarifa' => null, 'plantillas' => []]],
    'a schedule that does not hold together' => [fn () => ['tarifa' => [...TransferTariff::values(), 'iva' => '20.99']]],
    'a bad date' => [fn () => ['tarifa' => TransferTariff::values(), 'vigente_desde' => '01/04/2027']],
    'a template of another area' => [fn () => ['plantillas' => [($this->template)(TransferDocx::make(['x']), ['clave' => 'encargo-vendedor'])]]],
    'the same key twice' => [fn () => ['plantillas' => [($this->template)(TransferDocx::make(['x'])), ($this->template)(TransferDocx::make(['y']))]]],
    'not base64' => [fn () => ['plantillas' => [($this->template)('', ['docx' => '¡no!'])]]],
    'not a zip' => [fn () => ['plantillas' => [($this->template)('hola')]]],
    'a good schedule with a bad template' => [fn () => ['tarifa' => TransferTariff::values(), 'plantillas' => [($this->template)('hola')]]],
    'macros' => [fn () => ['plantillas' => [($this->template)(TransferDocx::make(['x'], ['word/vbaProject.bin' => 'x']))]]],
    'a macro document in disguise' => [fn () => ['plantillas' => [($this->template)(TransferDocx::make(['x'], ['[Content_Types].xml' => '<Types><Override ContentType="application/vnd.ms-word.document.macroEnabled.main+xml"/></Types>']))]]],
    'something fetched from outside' => [fn () => ['plantillas' => [($this->template)(TransferDocx::make(['x'], ['word/_rels/settings.xml.rels' => '<Relationships><Relationship Id="r1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/attachedTemplate" Target="https://example.com/x.dotm" TargetMode="External"/></Relationships>']))]]],
    'something from outside, written to look otherwise' => [fn () => ['plantillas' => [($this->template)(TransferDocx::make(['x'], ['word/_rels/settings.xml.rels' => '<Relationships><Relationship Id="a>b" TargetMode="&#69;xternal" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/attachedTemplate" Target="https://example.com/x.dotm"/></Relationships>']))]]],
    'an external entity' => [fn () => ['plantillas' => [($this->template)(TransferDocx::make(['x'], ['word/document.xml' => '<!DOCTYPE a [<!ENTITY b SYSTEM "file:///etc/passwd">]><a>&b;</a>']))]]],
    'broken XML' => [fn () => ['plantillas' => [($this->template)(TransferDocx::make(['</w:t>']))]]],
]);

it('is loaded from the command line', function () {
    $path = (string) tempnam(sys_get_temp_dir(), 'traspasos');
    file_put_contents($path, json_encode(['tarifa' => TransferTariff::values(), 'plantillas' => [($this->template)(TransferDocx::make(['x']))]]));
    $options = ['archivo' => $path, '--equipo' => $this->team->id];

    $this->artisan('clarto:traspasos-cargar', $options)->assertSuccessful();
    expect(Tariff::query()->sole()->only(['team_id', 'creado_por']))->toBe(['team_id' => $this->team->id, 'creado_por' => $this->user->id])->and(ourTemplates()->count())->toBe(1);

    $stranger = User::factory()->create();
    $this->artisan('clarto:traspasos-cargar', [...$options, '--usuario' => $stranger->email])->assertFailed();
    $this->artisan('clarto:traspasos-cargar', [...$options, '--equipo' => 999999])->assertFailed();
    $this->artisan('clarto:traspasos-cargar', ['archivo' => $path.'-no-existe'])->assertFailed();
    unlink($path);
    expect(Tariff::query()->count())->toBe(1);
});

it('leaves no file behind when something fails halfway', function () {
    FormTemplate::saving(function (FormTemplate $template): void {
        throw_if($template->key === 'traspaso-segunda', RuntimeException::class, 'Fallo ficticio');
    });
    $json = json_encode(['plantillas' => [($this->template)(TransferDocx::make(['x'])), ($this->template)(TransferDocx::make(['y']), ['clave' => 'traspaso-segunda'])]]);

    expect(fn () => PrivateSetup::load($this->team->id, $json, $this->user))->toThrow(RuntimeException::class)
        ->and(Storage::disk(config('firma.disk'))->allFiles())->toBe([])->and(ourTemplates()->count())->toBe(0);
});
