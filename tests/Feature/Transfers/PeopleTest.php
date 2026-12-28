<?php

declare(strict_types=1);

use App\Filament\Transfers\TransferResource\Pages\EditTransfer;
use App\Filament\Transfers\TransferResource\RelationManagers\PeopleRelationManager;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Signing\SignatureRequest;
use App\Transfers\Models\Person;
use App\Transfers\Models\Transfer;
use App\Transfers\Models\TransferSignature;
use App\Transfers\People;
use App\Transfers\Transfers;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\TransferTariff;

require_once __DIR__.'/../Intelligence/StudyHelpers.php';

/** Who takes part in a transfer. Invented people. */
beforeEach(function () {
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->member = fn (string $role, ?Team $team = null): User => b4Role(User::factory()->create(['current_team_id' => ($team ?? $this->team)->id, 'locale' => 'es']), $team ?? $this->team, $role);
    $this->sales = ($this->member)('staff');
    $this->colleague = ($this->member)('staff');
    $this->manager = ($this->member)(IntelligenceAccess::MANAGER);
    $this->foreigner = ($this->member)('admin', $this->other);

    $this->party = fn (string $name, ?Team $team = null, array $more = []): Party => Party::query()->create(['team_id' => ($team ?? $this->team)->id, 'created_by' => $this->manager->id, 'name' => $name, 'type' => 'vendor', ...$more]);
    $this->transfer = Transfers::save($this->team->id, $this->sales, ['nombre' => 'Bar Ficticio']);
    [$this->ana, $this->bea] = [($this->party)('Ana Ficticia', null, ['email' => 'ana@example.test', 'phone' => '+34 600 000 001']), ($this->party)('Bea Ficticia')];
    $this->add = fn (Party $party, string $role, ?Person $for = null, ?Transfer $transfer = null, ?User $by = null): Person => People::save($transfer ?? $this->transfer, $by ?? $this->sales, ['party_id' => $party->id, 'rol' => $role, 'representa_id' => $for?->id]);
    $this->refusal = fn (Closure $do): ?string => TransferTariff::refusal($do);
    $this->tab = fn (?Transfer $transfer = null): Testable => Livewire::test(PeopleRelationManager::class, ['ownerRecord' => $transfer ?? $this->transfer, 'pageClass' => EditTransfer::class]);
    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->team);
    };
    app()->setLocale('es');
    ($this->as)($this->sales);
});

it('adds, changes and takes out somebody from the tab, and tells it in the history', function () {
    $seller = ($this->add)($this->bea, 'vendedor');
    ($this->tab)()->callAction(TestAction::make('anadir')->table(), ['party_id' => $this->ana->id, 'rol' => 'representante', 'representa_id' => $seller->id, 'nota' => ' Llamar por la tarde '])->assertHasNoFormErrors()->assertNotified();
    $agent = $this->transfer->people()->where('party_id', $this->ana->id)->sole();
    expect($agent->only(['rol', 'representa_id', 'nota']))->toBe(['rol' => 'representante', 'representa_id' => $seller->id, 'nota' => 'Llamar por la tarde']);

    // How to reach her is read from the contact each time.
    ($this->tab)()->assertCanSeeTableRecords([$seller, $agent])->assertSeeHtml(['href="tel:+34600000001"', 'href="mailto:ana@example.test"'])->assertSee([$seller->label(), 'Llamar por la tarde']);
    $this->ana->update(['phone' => '600 000 002']);
    ($this->tab)()->assertSeeHtml('href="tel:600000002"');

    ($this->tab)()->mountAction(TestAction::make('cambiar')->table($agent))->assertSchemaStateSet(['rol' => 'representante', 'representa_id' => $seller->id])
        ->fillForm(['rol' => 'asesor', 'representa_id' => null, 'nota' => null])->callMountedAction()->assertHasNoFormErrors()->assertNotified();
    expect($agent->fresh()->only(['rol', 'representa_id', 'nota', 'party_id']))->toBe(['rol' => 'asesor', 'representa_id' => null, 'nota' => null, 'party_id' => $this->ana->id]);
    People::save($this->transfer, $this->sales, ['rol' => 'asesor'], $agent);   // the same as it was: no line

    ($this->tab)()->callAction(TestAction::make('quitar')->table($agent))->assertHasNoFormErrors()->assertNotified();
    expect($this->transfer->people()->pluck('id')->all())->toBe([$seller->id])->and(Party::query()->whereKey($this->ana->id)->exists())->toBeTrue()
        ->and(array_column($this->transfer->fresh()->historial, 'que'))->toBe(['creado', 'participante_anadido', 'participante_anadido', 'participante_cambiado', 'participante_quitado']);
    Livewire::test(EditTransfer::class, ['record' => $this->transfer->getRouteKey()])->mountAction('historial')
        ->assertMountedActionModalSee([__('traspasos_participantes.historial.participante_quitado'), 'Ana Ficticia · Asesor']);
});

it('lets a contact be several things, and none of them twice', function () {
    $seller = ($this->add)($this->ana, 'vendedor');
    $owner = ($this->add)($this->ana, 'propietario_local');
    expect($this->transfer->people()->count())->toBe(2)
        ->and(($this->refusal)(fn () => ($this->add)($this->ana, 'vendedor')))->toBe('traspasos_participantes.motivos.repetido')
        ->and(($this->refusal)(fn () => People::save($this->transfer, $this->sales, ['rol' => 'vendedor'], $owner)))->toBe('traspasos_participantes.motivos.repetido')
        ->and(($this->refusal)(fn () => ($this->add)($this->bea, 'inventado')))->toBe('ficha_dato_no_valido')
        ->and(($this->refusal)(fn () => People::save($this->transfer, $this->sales, ['party_id' => $this->bea->id])))->toBe('datos_no_validos');
    ($this->tab)()->callAction(TestAction::make('anadir')->table(), ['party_id' => $this->ana->id, 'rol' => 'vendedor'])
        ->assertNotified(__('traspasos_participantes.motivos.repetido', ['nombre' => $seller->label()]));
    expect($this->transfer->people()->count())->toBe(2);
});

it('lets somebody act only for another one of the same transfer, and never in a circle', function () {
    $refused = 'traspasos_participantes.motivos.representa';
    $elsewhere = ($this->add)($this->bea, 'vendedor', null, Transfers::save($this->team->id, $this->sales, ['nombre' => 'Otro Bar']));
    $ana = ($this->add)($this->ana, 'vendedor');
    $bea = ($this->add)($this->bea, 'representante', $ana);
    $eva = ($this->add)(($this->party)('Eva Ficticia'), 'asesor', $bea);
    $change = fn (Person $person, mixed $for): ?string => ($this->refusal)(fn () => People::save($this->transfer, $this->sales, ['representa_id' => $for], $person));

    expect($change($eva, $elsewhere->id))->toBe($refused)->and($change($ana, $ana->id))->toBe($refused)->and($change($ana, $bea->id))->toBe($refused)
        ->and($change($ana, $eva->id))->toBe($refused)->and($change($eva, 'x'))->toBe($refused)->and($change($eva, [$ana->id]))->toBe($refused)
        // Nor as something else they are.
        ->and(($this->refusal)(fn () => ($this->add)($this->ana, 'asesor', $ana)))->toBe($refused)
        ->and($change($eva, $ana->id))->toBeNull();

    ($this->tab)()->callAction(TestAction::make('cambiar')->table($ana), ['representa_id' => $bea->id])->assertHasFormErrors(['representa_id']);
    ($this->tab)()->callAction(TestAction::make('cambiar')->table($eva), ['representa_id' => $elsewhere->id])->assertHasFormErrors(['representa_id']);
    expect($ana->fresh()->representa_id)->toBeNull()->and($eva->fresh()->representa_id)->toBe($ana->id);
});

it('warns before leaving somebody without who represents them, or a representative with nobody', function () {
    $seller = ($this->add)($this->bea, 'vendedor');
    $agent = ($this->add)($this->ana, 'representante', $seller);
    foreach ([[$agent, $seller->label()], [$seller, $agent->label()]] as [$person, $named]) {
        expect(($this->refusal)(fn () => People::remove($this->transfer, $this->sales, $person)))->toBe('traspasos_participantes.motivos.sin_avisar');
        ($this->tab)()->mountAction(TestAction::make('quitar')->table($person))->assertMountedActionModalSee($named)->callMountedAction()->assertHasFormErrors(['enterado']);
    }
    ($this->tab)()->callAction(TestAction::make('quitar')->table($seller), ['enterado' => true])->assertHasNoFormErrors()->assertNotified();
    expect($this->transfer->people()->sole()->only(['id', 'representa_id']))->toBe(['id' => $agent->id, 'representa_id' => null]);
});

it('does not take out whoever has papers to sign', function () {
    $person = ($this->add)($this->ana, 'vendedor');
    $request = SignatureRequest::query()->create(['team_id' => $this->team->id, 'title' => 'Documento inventado', 'driver' => 'simulado']);
    TransferSignature::query()->create(['transfer_id' => $this->transfer->id, 'person_id' => $person->id, 'tipo' => 'confidencialidad', 'signature_request_id' => $request->id]);

    expect(($this->refusal)(fn () => People::remove($this->transfer, $this->sales, $person, true)))->toBe('traspasos_participantes.motivos.con_firmas');
    ($this->tab)()->callAction(TestAction::make('quitar')->table($person))->assertNotified(__('traspasos_participantes.motivos.con_firmas', ['nombre' => $person->label()]));
    expect($person->fresh())->not->toBeNull()->and(TransferSignature::query()->sole()->person_id)->toBe($person->id);
});

it('takes only contacts of the company, looked for and never listed whole', function () {
    $theirs = ($this->party)('Ana Ajena', $this->other);
    $deleted = ($this->party)('Ana Borrada');
    $deleted->delete();
    foreach ([$theirs->id, $deleted->id, 999999, null, 'x', [$this->ana->id]] as $id) {
        expect(($this->refusal)(fn () => People::save($this->transfer, $this->sales, ['party_id' => $id, 'rol' => 'vendedor'])))->toBe('cliente_no_valido');
    }
    $page = ($this->tab)()->mountAction(TestAction::make('anadir')->table());
    $select = $page->instance()->getSchema('mountedActionSchema0')->getFlatFields()['party_id'];
    expect($select->getOptions())->toBe([])->and($select->getSearchResults('Ana'))->toBe([$this->ana->id => 'Ana Ficticia']);
    $page->assertDontSee('Bea Ficticia')->fillForm(['party_id' => $theirs->id, 'rol' => 'vendedor'])->callMountedAction()->assertHasFormErrors(['party_id'])->assertDontSee('Ana Ajena');
    expect(Person::query()->count())->toBe(0);
});

it('creates a contact with the form of the panel, only for whoever may add contacts', function () {
    $new = TestAction::make('createOption')->schemaComponent('party_id');
    ($this->tab)()->mountAction(TestAction::make('anadir')->table())->assertMountedActionModalSee(__('traspasos_participantes.ayudas.contacto_sin_alta'))->assertActionHidden($new);

    $permission = DB::table('permissions')->where('name', 'Create:Party')->value('id') ?? DB::table('permissions')->insertGetId(['name' => 'Create:Party', 'guard_name' => 'web']);
    DB::table('role_has_permissions')->insertOrIgnore(['role_id' => DB::table('roles')->where('team_id', $this->team->id)->where('name', 'staff')->value('id'), 'permission_id' => $permission]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    setPermissionsTeamId($this->team->id);   // as the panel does
    ($this->as)($this->sales->fresh());
    ($this->tab)()->mountAction(TestAction::make('anadir')->table())->callAction($new, ['name' => 'Nueva Ficticia', 'type' => 'buyer', 'email' => 'nueva@example.test'])->assertHasNoFormErrors()
        ->fillForm(['rol' => 'interesado'])->callMountedAction()->assertHasNoFormErrors();
    expect(Party::query()->where('name', 'Nueva Ficticia')->sole()->team_id)->toBe($this->team->id)
        ->and($this->transfer->people()->sole()->only(['rol']))->toBe(['rol' => 'interesado'])->and($this->transfer->people()->sole()->name())->toBe('Nueva Ficticia');
});

it('is closed to whoever does not carry the transfer, colleague or of another company', function () {
    $person = ($this->add)($this->ana, 'vendedor');
    $theirs = Transfers::save($this->other->id, $this->foreigner, ['nombre' => 'Ajeno']);
    $foreign = ($this->add)(($this->party)('Ajena Ficticia', $this->other), 'vendedor', null, $theirs, $this->foreigner);
    $analyst = ($this->member)(IntelligenceAccess::ANALYST);

    foreach ([[$this->transfer, $this->colleague, $person], [$this->transfer, $this->foreigner, $person], [$this->transfer, $analyst, $person], [$theirs, $this->sales, $foreign], [$theirs, $this->manager, $foreign]] as [$transfer, $user, $one]) {
        expect(($this->refusal)(fn () => ($this->add)($this->bea, 'asesor', null, $transfer, $user)))->toBe('sin_permiso')
            ->and(($this->refusal)(fn () => People::save($transfer, $user, ['nota' => 'X'], $one)))->toBe('sin_permiso')
            ->and(($this->refusal)(fn () => People::remove($transfer, $user, $one, true)))->toBe('sin_permiso');
    }
    // Nor somebody of another transfer through one's own.
    expect(($this->refusal)(fn () => People::save($this->transfer, $this->sales, ['nota' => 'X'], $foreign)))->toBe('traspasos_participantes.motivos.ya_no_esta')
        ->and(($this->refusal)(fn () => People::remove($this->transfer, $this->sales, $foreign, true)))->toBe('traspasos_participantes.motivos.ya_no_esta')
        ->and(Person::query()->count())->toBe(2)->and($person->fresh()->nota)->toBeNull();

    ($this->tab)($theirs)->assertForbidden();
    // Whoever stops carrying it is stopped with the tab still open.
    $open = ($this->tab)();
    Transfers::save($this->team->id, $this->manager, ['user_id' => $this->colleague->id], $this->transfer->fresh());
    $open->call('$refresh')->assertForbidden();
    ($this->as)($this->manager);
    ($this->tab)()->assertCanSeeTableRecords([$person])->callAction(TestAction::make('anadir')->table(), ['party_id' => $this->bea->id, 'rol' => 'comprador'])->assertHasNoFormErrors();
    expect($this->transfer->people()->count())->toBe(2);
});

it('still shows who was there when their contact is deleted', function () {
    $person = ($this->add)($this->ana, 'vendedor');
    $this->ana->delete();
    ($this->tab)()->assertSee(__('traspasos_participantes.contacto_borrado'))->callAction(TestAction::make('cambiar')->table($person), ['nota' => 'Inventada'])->assertHasNoFormErrors();
    expect($person->fresh()->nota)->toBe('Inventada');
});

it('says the same in Spanish, English and Turkish, and has a word for every role', function () {
    $keys = fn (string $locale): array => array_keys(Arr::dot(require lang_path($locale.'/traspasos_participantes.php')));
    expect($keys('en'))->toBe($keys('es'))->and($keys('tr'))->toBe($keys('es'))->and(array_keys(__('traspasos_participantes.roles')))->toBe(Person::ROLES);
});
