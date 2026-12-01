<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Collaborators\Collaborations;
use App\Collaborators\Collaborator;
use App\Collaborators\CollaboratorNotice;
use App\Collaborators\CollaboratorProperty;
use App\Collaborators\InterestedReferral;
use App\Collaborators\InterestedReferrals;
use App\Filament\Collaborators\PropertyCollaborators;
use App\Filament\Resources\CollaboratorResource\RelationManagers\AssignmentsRelationManager;
use App\Filament\Resources\CollaboratorResource\Pages\EditCollaborator;
use App\Models\User;
use App\Models\WhatsAppLine;
use App\Modules\ClartoModules;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Leads\Models\Lead;
use Liberu\RealEstate\Properties\Models\Property;
use RuntimeException;
use Throwable;

/**
 * «Avisar de un interesado» end to end with FICTITIOUS data and simulated providers (WAHA via Http::fake, e-mail to
 * the in-memory "array" mailer): the interested person's record is linked to the collaborator of the property, the
 * collaborator gets e-mail + WhatsApp with the person's data in their language, from the property record and from the
 * collaborator's record; refusals; audit without personal data; nothing to GoHighLevel. Database rolled back.
 *
 *   php artisan clarto:interesados-prueba
 */
final class TestInterestedReferrals extends Command
{
    protected $signature = 'clarto:interesados-prueba';

    protected $description = 'Test «Avisar de un interesado» to collaborators (fictitious data, simulated WAHA and e-mail, database rolled back)';

    private int $pass = 0;

    private int $fail = 0;

    /** @var list<array<string, mixed>> */
    private array $whatsappSent = [];

    public function handle(): int
    {
        config(['whatsapp.url' => 'http://waha.prueba:3000', 'whatsapp.api_key' => 'clave-prueba', 'whatsapp.session' => 'default',
            'mail.default' => 'array', 'tarmio.driver' => 'simulado', 'queue.default' => 'sync', 'ghl.token' => 'token-prueba', 'ghl.api_url' => 'https://ghl.prueba']);
        Mail::forgetMailers();
        Http::preventStrayRequests();
        Http::fake(function (ClientRequest $request) {
            if (! str_starts_with($request->url(), 'http://waha.prueba:3000')) {
                return Http::response(['message' => 'unexpected'], 500);
            }
            if ((string) parse_url($request->url(), PHP_URL_PATH) === '/api/sendText') {
                $this->whatsappSent[] = $request->data();

                return Http::response(['id' => 'true_'.$request->data()['chatId'].'_'.Str::upper(Str::random(16))], 201);
            }

            return Http::response(['name' => 'default', 'status' => 'WORKING', 'me' => ['id' => '34960000000@c.us']]);
        });

        DB::beginTransaction();
        try {
            $this->scenarios();
        } catch (Throwable $e) {
            $this->check('sin excepciones inesperadas', false, $e::class.': '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        } finally {
            DB::rollBack();
            auth()->guard('web')->logout();
        }
        $this->line(sprintf('RESULT: %d passed, %d failed (WAHA and e-mail simulated; database rolled back)', $this->pass, $this->fail));

        return $this->fail === 0 ? self::SUCCESS : self::FAILURE;
    }

    private function scenarios(): void
    {
        $team = Team::query()->oldest()->firstOrFail();
        $teamId = (int) $team->getKey();
        $staff = User::query()->findOrFail($team->user_id);
        $staff->forceFill(['current_team_id' => $teamId]);
        auth()->guard('web')->setUser($staff);
        auth()->shouldUse('web');
        if (in_array('whatsapp', ClartoModules::keys(), true)) {
            ClartoModules::enable('whatsapp');
        }
        ClartoModules::enable(Collaborations::MODULE);
        WhatsAppLine::forTeam($teamId)->update(['status' => WhatsAppLine::WORKING]);
        $tag = Str::upper(Str::random(5));

        $property = Property::query()->create(['team_id' => $teamId, 'created_by' => $staff->id, 'title' => "Planta baja ficticia {$tag}", 'address' => 'Calle Ficticia 1, 46520 Sagunto',
            'postal_code' => '46520', 'property_type' => 'apartment', 'status' => 'available', 'deal_type' => 'sale', 'price' => 139900, 'area_sqft' => 61, 'bedrooms' => 3]);
        $other = Property::query()->create(['team_id' => $teamId, 'created_by' => $staff->id, 'title' => "Otro piso ficticio {$tag}", 'address' => 'Calle Ficticia 2',
            'property_type' => 'apartment', 'status' => 'available', 'deal_type' => 'sale', 'price' => 99000]);
        $red = Collaborator::query()->create(['team_id' => $teamId, 'kind' => 'empresa', 'name' => "Red Ficticia {$tag} SL", 'email' => "red.{$tag}@example.test",
            'whatsapp' => '+34 600 555 666', 'locale' => 'es', 'owner_id' => $staff->id, 'status' => Collaborator::ACTIVE, 'created_by' => $staff->id]);
        $turk = Collaborator::query()->create(['team_id' => $teamId, 'kind' => 'persona', 'name' => "Ayşe Ficticia {$tag}", 'email' => "ayse.{$tag}@example.test",
            'whatsapp' => '+34 600 777 888', 'locale' => 'tr', 'owner_id' => $staff->id, 'status' => Collaborator::ACTIVE, 'created_by' => $staff->id]);
        foreach ([$red, $turk] as $c) {
            CollaboratorProperty::query()->create(['team_id' => $teamId, 'collaborator_id' => $c->id, 'property_id' => $property->id, 'relation' => 'aportado',
                'authorised_price' => 139900, 'availability' => 'disponible', 'assigned_at' => now()]);
        }
        $lead = Lead::query()->create(['team_id' => $teamId, 'name' => "Comprador Ficticio {$tag}", 'email' => "comprador.{$tag}@example.test", 'phone' => '611 222 333',
            'source' => 'manual', 'status' => 'new']);
        $mails = fn (): \Illuminate\Support\Collection => collect(app(MailManager::class)->mailer('array')->getSymfonyTransport()->messages());

        // 1. From the property: the person goes to the collaborator, by e-mail and WhatsApp, with their data.
        $mailsBefore = $mails()->count();
        $referral = InterestedReferrals::send($property, $red, $lead, 'Puede visitar el sábado por la mañana.');
        $notice = CollaboratorNotice::query()->find($referral->notice_id);
        $mail = $mails()->slice($mailsBefore)->first(fn ($m) => collect($m->getOriginalMessage()->getTo())->contains(fn ($a) => $a->getAddress() === $red->email));
        $text = (string) $mail?->getOriginalMessage()->getTextBody().(string) $mail?->getOriginalMessage()->getHtmlBody();
        $wa = collect($this->whatsappSent)->first(fn (array $m): bool => str_starts_with((string) ($m['chatId'] ?? ''), '34600555666'));
        $this->check('aviso enviado por correo y WhatsApp, vinculado al interesado, al colaborador y al inmueble', $notice?->status === CollaboratorNotice::SENT
            && $referral->collaborator_id === $red->id && $referral->property_id === $property->id && $referral->lead_id === $lead->id && $mail !== null && $wa !== null,
            json_encode([$notice?->only(['status', 'email_status', 'whatsapp_status', 'last_error'])]));
        $this->check('el correo y el WhatsApp llevan nombre, teléfono y correo del interesado, la referencia del inmueble y la nota',
            str_contains($text, $lead->name) && str_contains($text, '611 222 333') && str_contains($text, (string) $lead->email) && str_contains($text, $property->reference())
            && str_contains($text, 'sábado') && str_contains((string) ($wa['text'] ?? ''), $lead->name) && str_contains((string) ($wa['text'] ?? ''), '611 222 333')
            && str_contains((string) $mail?->getOriginalMessage()->getSubject(), 'Interesado en tu inmueble'), Str::limit($text, 400));
        $this->check('la ficha del interesado queda con el inmueble y su última actividad', (int) $lead->refresh()->property_id === $property->id && $lead->last_activity_at !== null);
        $log = DB::table('activity_log')->where('event', 'interesado_enviado')->where('subject_id', $property->id)->latest('id')->first();
        $this->check('queda en la auditoría sin datos personales del interesado', $log !== null && ! str_contains((string) $log->properties, '611 222 333')
            && ! str_contains((string) $log->properties, (string) $lead->email) && str_contains((string) $log->properties, '"interesado":'.$lead->id));

        // 2. In the collaborator's language.
        $mailsBefore = $mails()->count();
        InterestedReferrals::send($property, $turk, $lead);
        $trMail = $mails()->slice($mailsBefore)->first(fn ($m) => collect($m->getOriginalMessage()->getTo())->contains(fn ($a) => $a->getAddress() === $turk->email));
        $this->check('en el idioma del colaborador (turco)', str_contains((string) $trMail?->getOriginalMessage()->getSubject(), 'ilgilenen')
            && str_contains((string) $trMail?->getOriginalMessage()->getTextBody(), 'İlgilenen kişi'), (string) $trMail?->getOriginalMessage()->getSubject());

        // 3. Refusals: not assigned to them, collaborator deactivated, no contact for the person, no channel.
        $refused = function (callable $fn): bool {
            try {
                $fn();

                return false;
            } catch (RuntimeException) {
                return true;
            }
        };
        $count = InterestedReferral::query()->count();
        $noContact = Lead::query()->make(['team_id' => $teamId, 'name' => 'Sin contacto', 'email' => '', 'phone' => null]);
        $this->check('rechaza: inmueble que no lleva ese colaborador, interesado sin teléfono ni correo', $refused(fn () => InterestedReferrals::send($other, $red, $lead))
            && $refused(fn () => InterestedReferrals::send($property, $red, $noContact)) && InterestedReferral::query()->count() === $count);
        $red->forceFill(['status' => Collaborator::INACTIVE])->save();
        $this->check('rechaza: colaborador dado de baja', $refused(fn () => InterestedReferrals::send($property, $red, $lead)));
        $red->forceFill(['status' => Collaborator::ACTIVE])->save();

        // 4. The buttons: on the property record (its collaborators) and on the collaborator's record (its properties).
        Filament::setCurrentPanel('admin');
        Filament::setTenant($team, isQuiet: true);
        $fromProperty = (string) \Livewire\Livewire::test(PropertyCollaborators::class, ['propertyId' => $property->id])->html();
        $fromCollaborator = (string) \Livewire\Livewire::test(AssignmentsRelationManager::class, ['ownerRecord' => $red, 'pageClass' => EditCollaborator::class])->html();
        $this->check('botón «Avisar de un interesado» en la ficha del inmueble y en la del colaborador', str_contains($fromProperty, e(__('interesados.action')))
            && str_contains($fromCollaborator, e(__('interesados.action'))));

        // 4b. The collaborator's record in tabs (owner, 01/12/2026), the lists inside them, actions at the top.
        $record = (string) \Livewire\Livewire::test(EditCollaborator::class, ['record' => $red->id])->html();
        $tabs = array_map(fn (string $k): string => e(__('colaboradores.ficha.'.$k)), ['datos', 'firmas', 'inmuebles', 'portales', 'avisos', 'notas']);
        $this->check('ficha del colaborador en pestañas (Datos, Acuerdo y firmas, Inmuebles e importación, Portales, Avisos, Responsable y notas), con sus listas dentro y «Importar ahora» arriba',
            collect($tabs)->every(fn (string $tab): bool => str_contains($record, $tab)) && str_contains($record, e(__('interesados.action')))
            && str_contains($record, e($property->title)) && str_contains($record, e(__('colaboradores.ficha.code', ['code' => (string) $red->reference_code])))
            && str_contains($record, 'pestana'), implode(' | ', array_filter($tabs, fn (string $tab): bool => ! str_contains($record, $tab))));

        // 5. The button creates a new «Interesados» record and sends it.
        $assignment = CollaboratorProperty::query()->where('collaborator_id', $red->id)->where('property_id', $property->id)->firstOrFail();
        $before = InterestedReferral::query()->count();
        \Livewire\Livewire::test(PropertyCollaborators::class, ['propertyId' => $property->id])
            ->call('mountAction', 'interested', [], ['table' => true, 'recordKey' => (string) $assignment->getKey()])
            ->set('mountedActions.0.data.new', true)->set('mountedActions.0.data.name', "Nueva Interesada {$tag}")
            ->set('mountedActions.0.data.phone', '622 333 444')->set('mountedActions.0.data.email', "nueva.{$tag}@example.test")
            ->set('mountedActions.0.data.note', 'Busca para entrar ya.')->call('callMountedAction');
        $newLead = Lead::query()->where('email', "nueva.{$tag}@example.test")->first();
        $this->check('desde el botón: crea la ficha del interesado (con el inmueble) y avisa al colaborador', $newLead !== null && (int) $newLead->property_id === $property->id
            && InterestedReferral::query()->count() === $before + 1 && InterestedReferral::query()->latest('id')->first()?->lead_id === $newLead->id
            && collect($this->whatsappSent)->contains(fn (array $m): bool => str_contains((string) ($m['text'] ?? ''), "Nueva Interesada {$tag}")));

        $this->check('nada sale hacia GoHighLevel; solo WhatsApp simulado', Http::recorded()->every(fn (array $pair): bool => str_starts_with($pair[0]->url(), 'http://waha.prueba:3000')));
    }

    private function check(string $label, bool $ok, string $detail = ''): void
    {
        $ok ? $this->pass++ : $this->fail++;
        $this->line(($ok ? 'PASS  ' : 'FAIL  ').$label.(! $ok && $detail !== '' ? '  ['.$detail.']' : ''));
    }
}
