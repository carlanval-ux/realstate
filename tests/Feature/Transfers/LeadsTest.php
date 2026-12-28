<?php

declare(strict_types=1);

use App\Filament\Transfers\TransferResource\Pages\EditTransfer;
use App\Filament\Transfers\TransferResource\RelationManagers\LeadsRelationManager;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Transfers\Leads;
use App\Transfers\Models\Lead;
use App\Transfers\Models\Transfer;
use App\Transfers\People;
use App\Transfers\Transfers;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Parties\Models\Party;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\TransferTariff;

require_once __DIR__.'/../Intelligence/StudyHelpers.php';

/** Other services of CLARTO for those who take part in a transfer. Invented people. */
beforeEach(function () {
    Carbon::setTestNow(Carbon::parse('2027-03-10 11:00', 'Europe/Madrid')->utc());
    Http::preventStrayRequests();
    Mail::fake();
    $this->team = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->other = Team::factory()->create(['user_id' => User::factory()->create()->id]);
    $this->member = fn (string $role, ?Team $team = null): User => b4Role(User::factory()->create(['current_team_id' => ($team ?? $this->team)->id, 'locale' => 'es']), $team ?? $this->team, $role);
    $this->sales = ($this->member)('staff');
    $this->manager = ($this->member)(IntelligenceAccess::MANAGER);
    $this->party = fn (string $name): Party => Party::query()->create(['team_id' => $this->team->id, 'created_by' => $this->manager->id, 'name' => $name, 'type' => 'vendor']);
    $this->transfer = Transfers::save($this->team->id, $this->sales, ['nombre' => 'Bar Ficticio']);
    $this->ana = ($this->party)('Ana Ficticia');
    People::save($this->transfer, $this->sales, ['party_id' => $this->ana->id, 'rol' => 'vendedor']);
    $this->add = fn (array $more = []): Lead => Leads::save($this->transfer, $this->sales, ['party_id' => $this->ana->id, 'servicio' => 'seguros', ...$more]);
    $this->agreed = ['consentimiento' => 'llamada', 'consentimiento_el' => '2027-03-09'];
    $this->refusal = fn (Closure $do): ?string => ($reason = TransferTariff::refusal($do)) === null ? null : str_replace('traspasos_servicios.motivos.', '', $reason);
    $this->tab = fn (?Transfer $transfer = null): Testable => Livewire::test(LeadsRelationManager::class, ['ownerRecord' => $transfer ?? $this->transfer, 'pageClass' => EditTransfer::class]);
    $this->as = function (User $user): void {
        $this->actingAs($user);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::setTenant($this->team);
    };
    app()->setLocale('es');
    ($this->as)($this->sales);
});

it('does all of it from the tab, and tells nobody', function () {
    ($this->tab)()->assertSee(__('traspasos_servicios.avisos.solo_registro'))
        ->callAction(TestAction::make('anadir')->table(), ['party_id' => $this->ana->id, 'servicio' => 'seguros', 'nota' => ' Llamar por la tarde '])->assertHasNoFormErrors()->assertNotified();
    $lead = $this->transfer->leads()->sole();
    expect($lead->only(['estado', 'nota', 'consentimiento', 'user_id']))->toBe(['estado' => 'propuesta', 'nota' => 'Llamar por la tarde', 'consentimiento' => null, 'user_id' => $this->sales->id]);

    ($this->tab)()->assertSee('Ana Ficticia')->callAction(TestAction::make('cambiar')->table($lead), ['estado' => 'derivada'])->assertHasFormErrors(['consentimiento']);
    ($this->tab)()->callAction(TestAction::make('cambiar')->table($lead), ['estado' => 'derivada', 'consentimiento' => 'escrito', 'consentimiento_el' => '2027-03-11'])->assertHasFormErrors(['consentimiento_el']);
    ($this->tab)()->callAction(TestAction::make('cambiar')->table($lead), ['estado' => 'derivada', 'consentimiento' => 'escrito', 'consentimiento_el' => '2027-03-10'])->assertHasNoFormErrors()->assertNotified();
    expect($lead->fresh()->estado)->toBe('derivada')->and($lead->fresh()->consentimiento_el->toDateString())->toBe('2027-03-10');

    ($this->tab)()->assertSee(['10/03/2027', __('traspasos_servicios.formas.escrito')])->callAction(TestAction::make('retirar')->table($lead))->assertHasNoFormErrors()->assertNotified();
    expect($lead->fresh()->only(['estado', 'consentimiento', 'consentimiento_el']))->toBe(['estado' => 'interesado', 'consentimiento' => null, 'consentimiento_el' => null]);
    ($this->tab)()->assertActionHidden(TestAction::make('retirar')->table($lead));

    // What they agreed to stays in the history.
    expect(array_slice(array_column($this->transfer->fresh()->historial, 'que'), 2))->toBe(['servicio_anadido', 'servicio_cambiado', 'servicio_consentimiento', 'servicio_retirado']);
    Livewire::test(EditTransfer::class, ['record' => $this->transfer->getRouteKey()])->mountAction('historial')
        ->assertMountedActionModalSee([__('traspasos_servicios.historial.servicio_consentimiento'), 'Seguros · Ana Ficticia · Por escrito, 10/03/2027']);
    Mail::assertNothingOutgoing();
});

it('passes nobody on without having agreed to it, and asks how and when', function () {
    foreach (Lead::AGREED as $state) {
        expect(($this->refusal)(fn () => ($this->add)(['estado' => $state])))->toBe('sin_consentimiento');
    }
    foreach ([['consentimiento' => 'llamada'], ['consentimiento_el' => '2027-03-09'], ['consentimiento' => 'llamada', 'consentimiento_el' => '2027-03-11']] as $half) {
        expect(($this->refusal)(fn () => ($this->add)($half)))->toBe('consentimiento_incompleto');
    }
    expect(($this->refusal)(fn () => ($this->add)(['consentimiento' => 'inventado', 'consentimiento_el' => '2027-03-09'])))->toBe('ficha_dato_no_valido')->and(Lead::query()->count())->toBe(0);

    $lead = ($this->add)(['estado' => 'derivada', ...$this->agreed]);
    expect(($this->refusal)(fn () => Leads::save($this->transfer, $this->sales, ['consentimiento' => null, 'consentimiento_el' => null], $lead)))->toBe('retirar_aparte');
    // The screen does not send the day once the way is emptied.
    expect(($this->refusal)(fn () => Leads::save($this->transfer, $this->sales, ['consentimiento' => null], $lead)))->toBe('retirar_aparte');
    // What they have already taken on stays when they no longer agree, and can still be written on.
    Leads::save($this->transfer, $this->sales, ['estado' => 'ganada'], $lead);
    expect(Leads::withdraw($this->transfer, $this->sales, $lead)->estado)->toBe('ganada')
        ->and(Leads::save($this->transfer, $this->sales, ['nota' => 'Inventada'], $lead)->only(['estado', 'nota', 'consentimiento']))->toBe(['estado' => 'ganada', 'nota' => 'Inventada', 'consentimiento' => null])
        ->and(($this->refusal)(fn () => Leads::save($this->transfer, $this->sales, ['estado' => 'derivada'], $lead)))->toBe('sin_consentimiento')
        ->and(($this->refusal)(fn () => Leads::withdraw($this->transfer, $this->sales, $lead)))->toBe('ha_cambiado');
});

it('has one alive for each person and service, and asks why the others were lost', function () {
    $lead = ($this->add)();
    expect(($this->refusal)(fn () => ($this->add)()))->toBe('repetida')
        ->and(($this->refusal)(fn () => Leads::save($this->transfer, $this->sales, ['estado' => 'perdida'], $lead)))->toBe('sin_motivo');
    ($this->add)(['servicio' => 'energia']);
    Leads::save($this->transfer, $this->sales, ['estado' => 'perdida', 'motivo' => 'Ya tiene uno'], $lead);
    ($this->add)();
    expect(Lead::query()->count())->toBe(3)
        ->and(($this->refusal)(fn () => Leads::save($this->transfer, $this->sales, ['estado' => 'interesado'], $lead)))->toBe('repetida')
        ->and(($this->refusal)(fn () => ($this->add)(['servicio' => 'inventado'])))->toBe('ficha_dato_no_valido')
        ->and(($this->refusal)(fn () => ($this->add)(['servicio' => null])))->toBe('datos_no_validos');
});

it('does not write over what somebody else has changed', function () {
    $lead = ($this->add)(['estado' => 'derivada', ...$this->agreed]);
    $page = ($this->tab)()->mountAction(TestAction::make('cambiar')->table($lead));
    Leads::withdraw($this->transfer, $this->manager, $lead);
    // Saving the old screen would bring back what they took back.
    $page->fillForm(['nota' => 'Inventada'])->callMountedAction()->assertNotified(__('traspasos_servicios.motivos.ha_cambiado'));
    expect($lead->fresh()->only(['estado', 'consentimiento', 'nota']))->toBe(['estado' => 'interesado', 'consentimiento' => null, 'nota' => null]);
    $lines = count($this->transfer->fresh()->historial);
    Leads::save($this->transfer, $this->sales, ['estado' => 'interesado'], $lead);   // the same as it was: no line
    expect($this->transfer->fresh()->historial)->toHaveCount($lines);
});

it('is only for those who take part, and for whoever carries the transfer', function () {
    $outsider = ($this->party)('Bea Ficticia');
    foreach ([$outsider->id, 999999, null, 'x'] as $id) {
        expect(($this->refusal)(fn () => ($this->add)(['party_id' => $id])))->toBe('participante');
    }
    $lead = ($this->add)();
    $theirs = Transfers::save($this->other->id, $foreigner = ($this->member)('admin', $this->other), ['nombre' => 'Ajeno']);
    foreach ([[$this->transfer, ($this->member)('staff')], [$this->transfer, $foreigner], [$this->transfer, ($this->member)(IntelligenceAccess::ANALYST)], [$theirs, $this->manager]] as [$transfer, $user]) {
        expect(($this->refusal)(fn () => Leads::save($transfer, $user, ['nota' => 'X'], $lead)))->toBe('sin_permiso')->and(($this->refusal)(fn () => Leads::withdraw($transfer, $user, $lead)))->toBe('sin_permiso');
    }
    // Nor one of another transfer through one's own.
    expect(($this->refusal)(fn () => Leads::save(Transfers::save($this->team->id, $this->sales, ['nombre' => 'Otro']), $this->sales, ['nota' => 'X'], $lead)))->toBe('ha_cambiado');
    ($this->tab)($theirs)->assertForbidden();
    ($this->as)(($this->member)('staff'));
    ($this->tab)()->assertForbidden();

    ($this->as)($this->sales);
    $empty = Transfers::save($this->team->id, $this->sales, ['nombre' => 'Vacío']);
    ($this->tab)($empty)->assertActionHidden(TestAction::make('anadir')->table())->assertSee(__('traspasos_servicios.vacio_sin_participantes'));
    $this->ana->delete();
    ($this->tab)()->assertSee(__('traspasos_participantes.contacto_borrado'));
});

it('does not pass on somebody who no longer takes part, but lets it be closed', function () {
    $lead = ($this->add)($this->agreed);
    expect(collect($this->transfer->fresh()->historial)->pluck('datos.lead_id')->slice(-2)->values()->all())->toBe([$lead->id, $lead->id]);
    $this->ana->delete();
    expect(($this->refusal)(fn () => Leads::save($this->transfer, $this->sales, ['estado' => 'derivada'], $lead)))->toBe('no_participa')
        ->and(Leads::save($this->transfer, $this->sales, ['nota' => 'Inventada'], $lead)->nota)->toBe('Inventada')
        ->and(Leads::save($this->transfer, $this->sales, ['estado' => 'perdida', 'motivo' => 'Ya no participa'], $lead)->estado)->toBe('perdida')
        ->and(Leads::withdraw($this->transfer, $this->sales, $lead)->consentimiento)->toBeNull();
});

it('says the same in Spanish, English and Turkish, and has words for everything', function () {
    foreach (['traspasos_servicios', 'traspasos_indicadores'] as $file) {
        $keys = fn (string $locale): array => array_keys(Arr::dot(require lang_path($locale.'/'.$file.'.php')));
        expect($keys('en'))->toBe($keys('es'))->and($keys('tr'))->toBe($keys('es'));
    }
    expect(array_keys(__('traspasos_servicios.servicios')))->toBe(Lead::SERVICES)->and(array_keys(__('traspasos_servicios.estados')))->toBe(Lead::STATES)->and(array_keys(__('traspasos_servicios.formas')))->toBe(Lead::WAYS);
});
