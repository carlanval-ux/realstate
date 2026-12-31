<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Event;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Service;
use App\Capture\Models\Settings;
use App\Capture\Models\Text;
use App\Models\PropertyTerms;
use App\Modules\ClartoModules;
use App\Owners\OwnerIntake;
use App\Owners\OwnerIntakes;
use App\Owners\OwnerProfile;
use App\Signing\FormTemplate;
use App\Signing\SignatureRequest;
use App\Signing\SignatureSigner;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use App\Signing\TemplateEditor;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;
use Throwable;

/**
 * From «they accept» to the signed sale mandate, with what the panel already had: the owner form (OwnerIntakes), the
 * sale terms of the property (PropertyTerms), the approved documents of «Formularios» and their signature (Signing). It
 * only ties them to one opportunity: that home, that form and that document, by their ids and never by a phone number.
 */
final class Mandates
{
    public const STATES = ['pendiente_datos', 'datos_recibidos', 'preparado', 'pendiente_firma', 'firmado', 'rechazado', 'caducado'];

    /** From where a mandate can be prepared: somebody has already spoken to the owner. */
    public const FROM = ['conversacion', 'cualificado', 'cita', 'cita_pendiente', 'cita_cancelada', 'negociacion', 'encargo'];

    /** What the document has to say by itself: the penalty is not the same for every service. */
    private const PENALTY_KEY = 'venta_penalizacion_pct';

    /** What says in it that there is no term. */
    private const OPEN_KEY = 'venta_sin_plazo';

    /** The company's words for the types CASAFARI uses. One that is not here («other», «investment») is asked with nothing chosen. */
    private const HOME_TYPES = ['apartment' => ['apartment', 'flat', 'duplex', 'studio', 'loft', 'ground_floor', 'penthouse'], 'house' => ['house', 'country_house'], 'townhouse' => ['townhouse'], 'villa' => ['villa', 'chalet'],
        'parking' => ['garage', 'parking'], 'storage' => ['storage'], 'commercial' => ['retail', 'restaurant', 'other_commercial', 'commercial', 'office', 'warehouse', 'industrial'], 'land' => ['plot', 'land', 'terrain', 'rustic', 'urban_plot']];

    /**
     * What was agreed on the call. The company sets the limits of each service: outside them nothing is prepared.
     *
     * @param  array{servicio_id: int|string, comision: float|string, meses: int|string, precio: float|string, email?: ?string, party_id?: int|string|null, property_id?: int|string|null, contrato?: ?string}  $data  contrato: what was changed in the text of the document
     * @return string the state it is left in
     *
     * @throws CaptureException
     */
    public static function prepare(Opportunity $on, array $data, ?int $userId): string
    {
        return self::alone($on, fn (): string => self::prepareNow($on, $data, $userId));
    }

    /** One at a time for each opportunity, on what it says now: two clicks never leave two documents to sign. */
    private static function alone(Opportunity $on, Closure $work): mixed
    {
        return Cache::lock('captacion.encargo.'.$on->getKey(), 120)->block(20, function () use ($on, $work): mixed {
            $on->refresh();

            return $work();
        });
    }

    /** @param array<string, mixed> $data */
    private static function prepareNow(Opportunity $on, array $data, ?int $userId): string
    {
        if (! in_array($on->estado, self::FROM, true) || $on->firma?->status === 'completada') {
            throw new CaptureException('cambio_imposible');
        }
        if (($refusal = $on->refusal()) !== null) {
            throw new CaptureException($refusal);
        }
        [$service, $terms] = Service::agreed($on->team_id, $data);
        $party = filled($data['party_id'] ?? null) ? Party::query()->where('team_id', $on->team_id)->find($data['party_id']) : null;
        $property = $party !== null && filled($data['property_id'] ?? null) ? self::homes($party)->firstWhere('id', (int) $data['property_id']) : null;
        if ((filled($data['party_id'] ?? null) && $party === null) || (filled($data['property_id'] ?? null) && $property === null)) {
            throw new CaptureException('ficha_de_otro');
        }
        if ($property !== null && self::taken($on, $property)) {
            throw new CaptureException('inmueble_en_otra');
        }
        $own = self::own($party, $data['contrato'] ?? null, $userId);

        self::cancelOpen($on);
        self::drop($on);
        // Of the same owner and the same home, who else owns it, which they have already said, still counts.
        $kept = $party !== null && $property !== null && $on->party_id === $party->getKey() && $on->property_id === $property->getKey() ? array_intersect_key((array) $on->encargo, ['titulares' => 1]) : [];
        $on->forceFill([
            'servicio_id' => $service->getKey(), 'party_id' => $party?->getKey(), 'property_id' => $property?->getKey(), 'intake_id' => null, 'signature_request_id' => null,
            'email' => filled($data['email'] ?? null) ? mb_strtolower(trim((string) $data['email'])) : $on->email,
            'encargo' => [...$terms, 'texto' => $own, 'por' => $userId, 'en' => now()->toIso8601String(), ...$kept],
        ])->save();
        $on->unsetRelation('servicio')->unsetRelation('firma');
        Agenda::accepted($on);
        Funnel::move($on, 'encargo', 'encargo_preparado');
        // Whether there are more owners is only known by asking, unless they are already on the file: until then, only a company goes straight to signing.
        if ($party !== null && $property !== null && (isset($kept['titulares']) || self::type($party) === 'juridica' || self::coOwners($party) !== []) && self::nothingMissing($on, $party, $property)) {
            self::link($on, $party, $property);
            self::send($on, $userId);
        } else {
            self::ask($on, $party, $property, $userId);
        }

        return (string) $on->refresh()->encargo_estado;
    }

    /**
     * What was changed in the text of the document that owner would sign.
     *
     * @return ?array<string, mixed>
     *
     * @throws CaptureException
     */
    private static function own(?Party $party, ?string $state, ?int $userId): ?array
    {
        $template = OwnerIntakes::template($party === null ? 'fisica' : self::type($party), OwnerIntakes::SALE_TEMPLATE_KEY);
        try {
            return $template === null ? null : TemplateEditor::own($template, $state, $userId);
        } catch (SigningFailed $e) {
            throw new CaptureException($e->getMessage());
        }
    }

    /** «fisica» or «juridica» */
    private static function type(Party $party): string
    {
        return OwnerProfile::query()->where('party_id', $party->getKey())->value('person_type') ?? 'fisica';
    }

    /** That home already has a mandate, signed or on its way, in another opportunity. */
    private static function taken(Opportunity $on, Property $property): bool
    {
        return Opportunity::query()->where('property_id', $property->getKey())->whereKeyNot($on->getKey())->whereIn('estado', ['encargo', 'captado'])->exists();
    }

    /**
     * The document already out stops being possible to sign before another one goes. If that fails, there is no other one.
     *
     * @throws CaptureException
     */
    private static function cancelOpen(Opportunity $on): void
    {
        if ($on->firma === null || $on->firma->isFinal()) {
            return;
        }
        try {
            Signing::make()->cancel($on->firma);
        } catch (Throwable $e) {
            report($e);
            throw new CaptureException('firma_sin_anular');
        }
    }

    /** @return Collection<int, Property> the homes already on that owner's file */
    public static function homes(Party $party): Collection
    {
        return Property::query()->where('team_id', $party->team_id)->whereIn('id', Instruction::query()->where('party_id', $party->getKey())->select('property_id'))->orderByDesc('id')->get();
    }

    /** The secure form, with what is already known filled in: only what the mandate needs is asked for. */
    private static function ask(Opportunity $on, ?Party $party, ?Property $property, ?int $userId): void
    {
        [$intake, $url] = OwnerIntake::issue($party, $property, $userId, 'whatsapp', $on->team_id, $on->phone(), 'venta');
        $on->forceFill(['intake_id' => $intake->getKey(), 'encargo' => [...(array) $on->encargo, 'enlace' => $url]])->save();
        self::state($on, 'pendiente_datos');
        Sequences::start($on, 'datos');
    }

    /** The form's link while it can still be used; a new one when it has run out. */
    public static function dataLink(Opportunity $on): ?string
    {
        if ($on->encargo_estado !== 'pendiente_datos') {
            return null;
        }
        $intake = OwnerIntake::query()->find($on->intake_id);
        if ($intake?->state() === 'activo') {
            return $on->encargo['enlace'] ?? null;
        }
        if (! in_array($intake?->state(), ['caducado', 'bloqueado'], true)) {
            return null;
        }
        [$again, $url] = OwnerIntake::issue($intake->party, $intake->property, $intake->sent_by, 'whatsapp', $on->team_id, $on->phone(), 'venta');
        $on->forceFill(['intake_id' => $again->getKey(), 'encargo' => [...(array) $on->encargo, 'enlace' => $url]])->save();

        return $url;
    }

    /** The stage of the message the form goes out with when a person sends it on its own. */
    public const FORM = 'formulario';

    /** Whether the form can be sent to them on its own, at whatever stage they are. */
    public static function mayAsk(Opportunity $on): bool
    {
        return ! in_array($on->estado, ['captado', 'descartado', 'baja'], true) && in_array($on->encargo_estado, [null, 'pendiente_datos'], true) && $on->phone() !== null;
    }

    /**
     * The form for their data, sent there and then by a person. With no mandate under way nothing has been agreed: what
     * they send stays on their file and whoever carries it is told, and nothing goes out to be signed or is chased.
     *
     * @param  array{canales?: list<string>, email?: ?string, cuerpo: string, clave: string}  $data
     * @return array<string, ?string> why it did not go out by each way; null when it did
     *
     * @throws CaptureException
     */
    public static function sendForm(Opportunity $on, array $data, ?int $userId): array
    {
        return self::alone($on, function () use ($on, $data, $userId): array {
            if (! self::mayAsk($on)) {
                throw new CaptureException('cambio_imposible');
            }
            if (filled($data['email'] ?? null)) {
                Funnel::reach($on, null, (string) $data['email']);
            }
            $channels = array_values(array_intersect(Drafts::CHANNELS, (array) ($data['canales'] ?? [])));
            $url = self::dataLink($on) ?? self::looseLink($on, $channels[0] ?? 'whatsapp', $userId);
            $made = Campaigns::compose($on->campaign, $on, self::FORM, ['enlace_datos' => $url], new Text(['team_id' => $on->team_id, 'etapa' => self::FORM, 'cuerpo' => (string) $data['cuerpo']]));
            if ($made['falta'] !== []) {
                throw new CaptureException(Event::why('faltan_datos').' '.implode(', ', $made['falta']));
            }
            $out = [];
            foreach ($channels as $channel) {
                try {
                    Sender::manual($on, $made['cuerpo'], $data['clave'].':'.$channel, stage: self::FORM, channel: $channel);
                    $out[$channel] = null;
                } catch (CaptureException $e) {
                    $out[$channel] = $e->getMessage();
                }
            }

            return $out;
        });
    }

    /** What is written with the form, unless whoever sends it says something else. */
    public static function formMessage(Opportunity $on): string
    {
        $locale = $on->campaign->idioma ?? 'es';
        $phone = (string) Settings::forTeam($on->team_id)->get('telefono_llamada');

        return __('captacion.formulario.mensaje', ['hola' => Drafts::hello($on, $locale), 'llamando' => $phone === '' ? '' : __('captacion.formulario.o_llamando', ['telefono' => $phone], $locale)], $locale);
    }

    /** Sent again it is the same link, with its days counted from now. */
    private static function looseLink(Opportunity $on, string $channel, ?int $userId): string
    {
        $open = OwnerIntake::query()->find($on->intake_id);
        if ($open?->state() === 'activo' && filled($on->encargo['enlace'] ?? null)) {
            $open->forceFill(['expires_at' => now()->addDays(OwnerIntake::DAYS)])->save();

            return $on->encargo['enlace'];
        }
        $party = Party::query()->where('team_id', $on->team_id)->find($on->party_id);
        [$intake, $url] = OwnerIntake::issue($party, $party === null ? null : self::homes($party)->firstWhere('id', $on->property_id), $userId, $channel, $on->team_id, $channel === 'email' ? $on->email() : $on->phone(), 'venta');
        $on->forceFill(['intake_id' => $intake->getKey(), 'encargo' => [...(array) $on->encargo, 'enlace' => $url]])->save();

        return $url;
    }

    /** Whether that form is for a mandate whose terms are agreed, and not only for their data. */
    public static function agreed(OwnerIntake $intake): bool
    {
        return self::forIntake($intake)?->encargo_estado !== null;
    }

    public static function forIntake(OwnerIntake $intake): ?Opportunity
    {
        return $intake->isSale() ? Opportunity::query()->where('intake_id', $intake->getKey())->first() : null;
    }

    /**
     * What the form shows of an owner who has no file yet.
     *
     * @return array<string, mixed>
     */
    public static function known(OwnerIntake $intake): array
    {
        $on = self::forIntake($intake);

        return $on === null ? [] : ['first_name' => $on->person(), 'phone' => $on->phone(), 'email' => $on->email(), 'property_postal_code' => $on->lead?->cp, 'property_city' => $on->lead?->ciudad ?? $on->ciudad, 'property_city_ine' => $on->lead?->ine ?? $on->ine,
            'property_type' => collect(self::HOME_TYPES)->search(fn (array $types): bool => in_array($on->lead?->tipo, $types, true)) ?: null];
    }

    /** The home that owner already has with that cadastral reference: it is the same one, not another. */
    public static function sameHome(OwnerIntake $intake, Party $party, string $cadastral): ?Property
    {
        return blank($cadastral) || self::forIntake($intake) === null ? null : self::homes($party)->first(fn (Property $home): bool => $home->clartoTerms?->cadastral_reference === PropertyTerms::normalizeCadastral($cadastral));
    }

    /**
     * The owner has sent the form (OwnerIntakes::submit, already in their file and the home's).
     *
     * @param  list<string>  $review  what somebody has to look at in it before anybody signs anything
     * @return bool false: it is not one of these
     */
    public static function received(OwnerIntake $intake, array $review = []): bool
    {
        $on = self::forIntake($intake);

        return $on !== null && self::alone($on, fn (): bool => $on->intake_id === $intake->getKey() && ($on->encargo_estado === null || $on->estado === 'encargo') && self::receivedNow($on, $intake, $review));
    }

    /** @param list<string> $review */
    private static function receivedNow(Opportunity $on, OwnerIntake $intake, array $review): bool
    {
        $party = $intake->party()->first();
        $property = $intake->property()->first();
        $taken = self::taken($on, $property);   // only known now, by its cadastral reference: the terms of the other one stay
        $agreed = $on->encargo_estado !== null;
        if ($agreed && ! $taken) {
            self::link($on, $party, $property);
        }
        $on->forceFill(['encargo' => array_diff_key([...(array) $on->encargo, 'titulares' => $intake->answers['co_owners'] ?? []], ['enlace' => 1])])->save();
        if ($agreed) {
            self::state($on, 'datos_recibidos');
            Sequences::stop($on, 'datos', 'datos_recibidos');
        }
        $reference = $property->clartoTerms()->first()?->cadastral_reference;
        $repeated = filled($reference) && PropertyTerms::query()->where('team_id', $on->team_id)->where('cadastral_reference', $reference)->where('property_id', '!=', $property->getKey())->exists();
        if (! $agreed) {   // only their data: it is on file for whenever there is something to prepare, and nobody signs anything
            $on->forceFill(['party_id' => $party->getKey(), 'property_id' => $property->getKey(), 'ultima_interaccion' => now()])->save();
            self::carriedBy($on, $party);
            $why = mb_strimwidth(implode("\n", array_filter([$taken ? Event::why('inmueble_en_otra') : ($repeated ? __('captacion.encargo.catastro_repetido') : null), OwnerIntakes::reviewText($review)])), 0, 1500, '…') ?: null;
            $intake->forceFill(['outcome' => 'pendiente_agencia', 'outcome_detail' => $why])->save();
            Event::log($on->team_id, 'encargo', 'formulario_recibido', $on);
            Notices::closer($on, 'formulario:'.$intake->getKey(), __('captacion.avisos.formulario_recibido'), $why);

            return true;
        }
        if ($taken || $repeated || $review !== []) {
            // The same home in another mandate or on somebody else's file, or something missing or wrong: a person looks at it before anybody signs anything.
            $why = mb_strimwidth(implode("\n", array_filter([$taken ? Event::why('inmueble_en_otra') : ($repeated ? __('captacion.encargo.catastro_repetido') : null),
                ...$review === [] ? [] : [__('captacion.encargo.por_revisar', ['boton' => __('captacion.acciones.reintentar_encargo')]), ...array_map(fn (string $one): string => '- '.$one, $review)]])), 0, 1500, '…');
            self::stuck($on, $why);
            $intake->forceFill(['outcome' => 'pendiente_agencia', 'outcome_detail' => $why])->save();

            return true;
        }
        self::send($on, $intake->sent_by);

        return true;
    }

    /** Their document is already on another file: the form cannot say more to them, a person has to look at it. */
    public static function blocked(OwnerIntake $intake): void
    {
        $on = self::forIntake($intake);
        if ($on !== null) {
            Notices::closer($on, 'nif:'.$intake->getKey(), __('captacion.avisos.encargo_parado'), __('captacion.encargo.nif_en_otra_ficha'));
        }
    }

    /**
     * Papers attached to the form that could not be kept.
     *
     * @param  list<string>  $names
     */
    public static function filesLeft(OwnerIntake $intake, array $names): void
    {
        $on = self::forIntake($intake);
        if ($on !== null) {
            Notices::closer($on, 'archivos:'.$intake->getKey(), __('captacion.formulario.archivos_titulo'), __('captacion.formulario.archivos_aviso', ['archivos' => mb_strimwidth(implode(', ', $names), 0, 500, '…')]));
        }
    }

    /**
     * «Reintentar» once what was missing is there.
     *
     * @param  ?string  $state  what is changed now in the text of the document; null leaves it as it was
     *
     * @throws CaptureException
     */
    public static function retry(Opportunity $on, ?int $userId, ?string $state = null): string
    {
        return self::alone($on, fn (): string => self::retryNow($on, $userId, $state));
    }

    private static function retryNow(Opportunity $on, ?int $userId, ?string $state): string
    {
        if ($on->estado !== 'encargo' || $on->party_id === null || $on->property_id === null || ! in_array($on->encargo_estado, ['datos_recibidos', 'preparado', 'rechazado', 'caducado'], true)) {
            throw new CaptureException('cambio_imposible');
        }
        if ($state !== null) {
            $on->encargo = [...(array) $on->encargo, 'texto' => self::own(Party::query()->findOrFail($on->party_id), $state, $userId)];
        }
        self::cancelOpen($on);
        self::link($on, Party::query()->findOrFail($on->party_id), Property::query()->findOrFail($on->property_id));
        self::send($on, $userId);

        return (string) $on->refresh()->encargo_estado;
    }

    /** The agreed terms go into the home's own sale terms, which is where the document reads them. */
    private static function link(Opportunity $on, Party $party, Property $property): void
    {
        $agreed = (array) $on->encargo;
        $terms = PropertyTerms::query()->firstOrNew(['property_id' => $property->getKey()], ['team_id' => $property->team_id]);
        $terms->fill(['sale_mandate' => $agreed['exclusiva'] ? 'exclusiva' : 'sin_exclusiva', 'sale_months' => $agreed['meses'], 'sale_renewal' => $agreed['prorroga'],
            'sale_commission_pct' => $agreed['comision'], 'sale_price' => $agreed['precio'], 'sale_penalty_pct' => $agreed['penalizacion']])->save();
        $on->forceFill(['party_id' => $party->getKey(), 'property_id' => $property->getKey()])->save();
        self::carriedBy($on, $party);
    }

    private static function carriedBy(Opportunity $on, Party $party): void
    {
        $profile = OwnerProfile::for($party, 'formulario');
        if ($profile->responsible_user_id === null && $on->responsable_id !== null) {
            $profile->forceFill(['responsible_user_id' => $on->responsable_id])->save();   // the notices of the signature reach whoever carries it
        }
    }

    private static function nothingMissing(Opportunity $on, Party $party, Property $property): bool
    {
        $template = OwnerIntakes::template(self::type($party), OwnerIntakes::SALE_TEMPLATE_KEY);
        if ($template === null || blank($party->email) || blank($party->phone)) {
            return false;
        }
        if (array_any(self::coOwners($party), fn (array $one): bool => blank($one['tax_id']) || blank($one['email']))) {
            return false;
        }
        $ctx = Signing::context($party, $property, null);
        $agreed = array_flip([...PropertyTerms::SALE_KEYS, 'venta_modalidad']);   // send() writes them
        $fields = collect((array) $template->fields)->reject(fn (array $f): bool => isset($agreed[$f['key']]))->values()->all();

        return Signing::missing((clone $template)->forceFill(['fields' => $fields]), Signing::prefill($template, $ctx)['values']) === [];
    }

    /**
     * The approved document, with what was agreed, out for signature. With the module off or stopped it stays prepared; in
     * simulation too, except with one of ours.
     */
    private static function send(Opportunity $on, ?int $userId): void
    {
        $intake = OwnerIntake::query()->find($on->intake_id);
        self::state($on, 'preparado');
        $settings = Settings::forTeam($on->team_id);
        $off = ! ClartoModules::enabled(CaptureAccess::MODULE);
        if ($off || $settings->stopped()) {
            Event::log($on->team_id, 'encargo', $off ? 'modulo_apagado' : 'parada', $on, null, 'preparado');
            $intake?->forceFill(['outcome' => 'pendiente_agencia', 'outcome_detail' => __('captacion.encargo.apagado')])->save();

            return;
        }
        if ($settings->get('simulacion') && ! $on->prueba) {
            Event::log($on->team_id, 'encargo', 'simulado', $on, null, 'preparado');
            $intake?->forceFill(['outcome' => 'pendiente_agencia', 'outcome_detail' => __('captacion.encargo.simulado')])->save();

            return;
        }
        try {
            $party = Party::query()->findOrFail($on->party_id);
            $type = self::type($party);
            $template = OwnerIntakes::template($type, OwnerIntakes::SALE_TEMPLATE_KEY) ?? throw new SigningFailed(__('captacion.encargo.sin_plantilla'));
            if (! self::covers($template, (array) $on->encargo)) {
                throw new SigningFailed(__('captacion.encargo.plantilla_antigua'));
            }
            $more = ['venta_modalidad' => $on->encargo['servicio'] ?? null, 'venta_modalidad_alcance' => $on->encargo['alcance'] ?? null];   // which service it is, and what it includes
            [$request] = OwnerIntakes::contract($template, $party, Property::query()->findOrFail($on->property_id), null, $userId, $more, now()->addDays(max(1, (int) $settings->get('firma_dias')))->toDateString(), $on->encargo['texto'] ?? null);
        } catch (Throwable $e) {
            if (! $e instanceof SigningFailed) {
                report($e);
            }
            $why = mb_strimwidth($e instanceof SigningFailed ? $e->getMessage() : __('captacion.encargo.error'), 0, 400, '…');
            $intake?->forceFill(['outcome' => 'error_firma', 'outcome_detail' => $why])->save();
            self::stuck($on, $why);

            return;
        }
        $intake?->forceFill(['outcome' => 'firma_enviada', 'outcome_detail' => null, 'signature_request_id' => $request->getKey()])->save();
        $on->forceFill(['signature_request_id' => $request->getKey()])->save();
        $on->unsetRelation('firma');
        self::state($on, 'pendiente_firma');
        Sequences::start($on, 'firma');
    }

    /**
     * Whether that document says all that was agreed.
     *
     * @param  array<string, mixed>  $terms
     */
    public static function covers(FormTemplate $template, array $terms): bool
    {
        $keys = collect((array) $template->fields)->pluck('key');

        return (($terms['penalizacion'] ?? null) === null || $keys->contains(self::PENALTY_KEY)) && (($terms['meses'] ?? null) !== 0 || $keys->contains(self::OPEN_KEY));
    }

    /** @return array<string, array<string, mixed>> the others who own it, as they are on the file (OwnerProfile::coOwners) */
    private static function coOwners(Party $party): array
    {
        return OwnerProfile::query()->where('party_id', $party->getKey())->first()?->coOwners() ?? [];
    }

    /** Whoever still has to sign, among the owners. */
    public static function waiting(Opportunity $on): ?SignatureSigner
    {
        return $on->encargo_estado === 'pendiente_firma' ? $on->firma?->signers->first(fn (SignatureSigner $one): bool => str_starts_with($one->role, 'propietario') && $one->status !== 'firmado') : null;
    }

    /** The link of the owner we talk to; null once they have signed, even if others have not. */
    public static function signLink(Opportunity $on): ?string
    {
        $one = self::waiting($on);

        return $one?->role === 'propietario' ? $one->sign_url : null;
    }

    public static function of(SignatureRequest $request): ?Opportunity
    {
        return Opportunity::query()->where('signature_request_id', $request->getKey())->first();
    }

    /** Everybody has signed that document. */
    public static function signed(Opportunity $on, SignatureRequest $request): void
    {
        if ($on->estado === 'baja') {   // they signed and then asked for no more messages: the document stays, nobody writes
            Notices::toOperators($on->team_id, __('captacion.avisos.firmado_tras_baja'), $on->reference());

            return;
        }
        $agreed = (array) $on->encargo;
        $on->forceFill(['honorarios' => isset($agreed['precio']) ? round($agreed['precio'] * $agreed['comision'] / 100, 2) : $on->honorarios, 'borrar_en' => null])->save();
        self::state($on, 'firmado');
        Funnel::move($on, 'captado', 'encargo_firmado');
        Sequences::one($on, 'firmado', 'firmado:'.$request->getKey(), now());
        Notices::closer($on, 'firmado:'.$request->getKey(), __('captacion.avisos.firmado'), outside: false);   // OwnerIntakes::mandateSigned has just written to them
    }

    /** It was declined, ran out or was cancelled (Signing::reconcile, and every round in case nobody told). */
    public static function changed(SignatureRequest $request): void
    {
        $on = self::of($request);
        $state = ['rechazada' => 'rechazado', 'caducada' => 'caducado', 'anulada' => 'caducado'][$request->status] ?? null;
        if ($on === null || $state === null || $on->estado !== 'encargo' || $on->encargo_estado !== 'pendiente_firma') {
            return;
        }
        self::state($on, $state);
        Sequences::stop($on, 'firma', 'encargo_'.$state);
        Notices::closer($on, 'encargo:'.$request->getKey().':'.$state, __('captacion.avisos.encargo_'.$state));
    }

    /** Not that one any more: its form stops working and its document cannot be signed. What was signed stays. */
    public static function drop(Opportunity $on): void
    {
        OwnerIntake::query()->whereKey($on->intake_id)->whereNull('used_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
        Sequences::stop($on, 'datos', 'encargo_retirado');
        Sequences::stop($on, 'firma', 'encargo_retirado');
        if (in_array($on->encargo_estado, ['pendiente_datos', 'datos_recibidos', 'preparado', 'pendiente_firma'], true)) {
            $on->forceFill(['encargo_estado' => null, 'encargo_en' => now()])->save();
        }
        $id = $on->signature_request_id;
        if ($id !== null && SignatureRequest::query()->whereKey($id)->whereNotIn('status', SignatureRequest::FINAL)->exists()) {
            dispatch(function () use ($id): void {
                $request = SignatureRequest::query()->find($id);
                if ($request !== null && ! $request->isFinal()) {
                    Signing::make()->cancel($request);
                }
            })->afterCommit();
        }
    }

    private static function state(Opportunity $on, string $state): void
    {
        if ($on->encargo_estado === $state) {
            return;
        }
        $from = $on->encargo_estado;
        $on->forceFill(['encargo_estado' => $state, 'encargo_en' => now(), 'ultima_interaccion' => $state === 'datos_recibidos' ? now() : $on->ultima_interaccion])->save();
        Event::log($on->team_id, 'encargo', 'encargo_'.$state, $on, $from, $state);
        Ghl::soon($on);
    }

    private static function stuck(Opportunity $on, string $why): void
    {
        Event::log($on->team_id, 'error', $why, $on);
        Notices::closer($on, 'encargo:'.$on->getKey().':'.hash('xxh32', $why).':'.now()->toDateString(), __('captacion.avisos.encargo_parado'), $why);
    }
}
