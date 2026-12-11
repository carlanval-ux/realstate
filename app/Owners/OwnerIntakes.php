<?php

declare(strict_types=1);

namespace App\Owners;

use App\Filament\Owners\OwnerPropertyAction;
use App\Filament\Owners\OwnerResource;
use App\Filament\Pages\SendForSignature;
use App\Models\PropertyTerms;
use App\Models\User;
use App\Signing\FormTemplate;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Properties\Models\City;
use Liberu\RealEstate\Properties\Models\Property;
use Throwable;

/**
 * «Formulario del propietario»: what the owner fills in through their personal link, and what happens on sending:
 * their file, the property and its mandate are updated (every change recorded in the owner's history), the privacy
 * consent and the pre-contract withdrawal information are recorded, and the owner contract goes out for signature
 * with the active form whose key starts with TEMPLATE_KEY. With no active form nothing is sent: the request is left
 * ready and the team is told.
 */
final class OwnerIntakes
{
    /** Key (prefix) of the owner contract in «Formularios»: «contrato-propietario…». */
    public const TEMPLATE_KEY = 'contrato-propietario';

    public const PRIVACY_URL = 'https://clarto.es/privacidad';

    /**
     * What the form shows on opening: what the panel already knows, for the owner to check.
     *
     * @return array<string, mixed>
     */
    public static function defaults(OwnerIntake $intake): array
    {
        $party = $intake->party;
        $profile = OwnerProfile::query()->where('party_id', $party->getKey())->first();
        $property = $intake->property;
        $terms = $property?->clartoTerms;

        return array_filter([
            'first_name' => $profile?->first_name, 'last_name' => $profile?->last_name, 'tax_id' => $profile?->tax_id,
            'fiscal_address' => $profile?->fiscal_address, 'fiscal_postal_code' => $profile?->fiscal_postal_code, 'fiscal_city' => $profile?->fiscal_city,
            'phone' => $party->phone, 'email' => $party->email,
            'property_address' => $property?->address, 'property_postal_code' => $property?->postal_code, 'property_city' => $property?->city?->name,
            'cadastral_reference' => $terms?->cadastral_reference, 'expenses_included' => $terms?->expenses_included,
        ], fn ($v): bool => filled($v));
    }

    /** CLARTO already set the rent of this property: the owner is not asked for it. */
    public static function rentAlreadySet(OwnerIntake $intake): bool
    {
        return filled($intake->property?->clartoTerms?->rent_mode);
    }

    /**
     * Validates and applies a sending. On errors nothing changes except the failed-attempts counter.
     *
     * @param  array<string, mixed>  $input
     * @return array{ok: bool, errors: list<string>}
     */
    public static function submit(OwnerIntake $intake, array $input, ?string $ip = null, ?string $userAgent = null): array
    {
        return Cache::lock('propietario-formulario:'.$intake->getKey(), 60)->block(20, function () use ($intake, $input, $ip, $userAgent): array {
            $intake->refresh();
            if ($intake->state() !== 'activo') {
                return ['ok' => false, 'errors' => [__('propietarios.formulario.estado_'.$intake->state())]];
            }
            $validator = Validator::make($input, self::rules($intake), [], self::attributes());
            if ($validator->fails()) {
                $intake->increment('failed_attempts');

                return ['ok' => false, 'errors' => $validator->errors()->all()];
            }
            $data = $validator->validated();

            DB::transaction(fn () => self::apply($intake, $data, $ip, $userAgent));
            self::sign($intake->refresh());

            return ['ok' => true, 'errors' => []];
        });
    }

    /** @return array<string, mixed> */
    private static function rules(OwnerIntake $intake): array
    {
        $rentSet = self::rentAlreadySet($intake);
        // A NIF already on another owner's file of the team (unique): the team has to look at it, not the form.
        $taken = fn ($v): bool => ! OwnerProfile::query()->where('team_id', $intake->team_id)->where('party_id', '!=', $intake->party_id)
            ->where('tax_id', SpanishIds::normalize($v))->exists();
        $check = fn (callable $valid, string $message): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($valid, $message): void {
            if (filled($value) && ! $valid($value)) {
                $fail(__($message));
            }
        };

        return [
            'first_name' => ['required', 'string', 'max:200'],
            'last_name' => ['required', 'string', 'max:200'],
            'tax_id' => ['required', 'string', 'max:20', $check(fn ($v): bool => in_array(SpanishIds::taxIdType($v), ['nif', 'nie'], true), 'propietarios.formulario.nif'), $check($taken, 'propietarios.formulario.nif_otro')],
            'fiscal_address' => ['required', 'string', 'max:255'],
            'fiscal_postal_code' => ['required', 'string', $check(fn ($v): bool => SpanishIds::provinceForPostalCode($v) !== null, 'propietarios.validation.postal_code')],
            'fiscal_city' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:30', $check([SpanishIds::class, 'isValidPhone'], 'propietarios.validation.phone')],
            'email' => ['required', 'string', 'max:255', $check([SpanishIds::class, 'isValidEmail'], 'propietarios.validation.email')],
            'property_address' => ['required', 'string', 'max:255'],
            'property_postal_code' => ['required', 'string', $check(fn ($v): bool => SpanishIds::provinceForPostalCode($v) !== null, 'propietarios.validation.postal_code')],
            'property_city' => ['required', 'string', 'max:120'],
            'cadastral_reference' => ['required', 'string', 'max:30', $check([PropertyTerms::class, 'isValidCadastral'], 'propietarios.validation.cadastral_reference')],
            'rent_mode' => $rentSet ? ['prohibited'] : ['required', 'in:'.implode(',', PropertyTerms::RENT_MODES)],
            'rent_fixed' => $rentSet ? ['prohibited'] : ['nullable', 'required_if:rent_mode,fija', 'numeric', 'min:1', 'max:99999999'],
            'rent_min' => $rentSet ? ['prohibited'] : ['nullable', 'required_if:rent_mode,negociable', 'numeric', 'min:1', 'max:99999999', 'lte:rent_max'],
            'rent_max' => $rentSet ? ['prohibited'] : ['nullable', 'required_if:rent_mode,negociable', 'numeric', 'min:1', 'max:99999999'],
            'expenses_included' => ['required', 'string', 'max:500'],
            'privacy' => ['accepted'],
            'early_start' => ['nullable', 'boolean'],
        ];
    }

    /** @return array<string, string> */
    private static function attributes(): array
    {
        return collect(['first_name', 'last_name', 'tax_id', 'fiscal_address', 'fiscal_postal_code', 'fiscal_city', 'phone', 'email', 'property_address',
            'property_postal_code', 'property_city', 'cadastral_reference', 'rent_mode', 'rent_fixed', 'rent_min', 'rent_max', 'expenses_included', 'privacy'])
            ->mapWithKeys(fn (string $f): array => [$f => '«'.__('propietarios.formulario.campo.'.$f).'»'])->all();
    }

    /** @param array<string, mixed> $data */
    private static function apply(OwnerIntake $intake, array $data, ?string $ip, ?string $userAgent): void
    {
        $party = $intake->party;
        $changed = [];
        $track = function (string $prefix, \Illuminate\Database\Eloquent\Model $model) use (&$changed): void {
            foreach (array_keys($model->getDirty()) as $field) {
                if (! in_array($field, ['updated_at', 'created_at', 'property_id', 'team_id'], true)) {
                    $changed[] = $prefix.'.'.$field;
                }
            }
            $model->save();
        };

        $party->fill(['name' => trim($data['first_name'].' '.$data['last_name']), 'email' => strtolower(trim($data['email'])), 'phone' => trim($data['phone'])]);
        $track('propietario', $party);

        $profile = OwnerProfile::for($party, 'formulario');
        $profile->fill([
            'person_type' => 'fisica', 'first_name' => trim($data['first_name']), 'last_name' => trim($data['last_name']), 'tax_id' => $data['tax_id'],
            'fiscal_address' => trim($data['fiscal_address']), 'fiscal_postal_code' => trim($data['fiscal_postal_code']), 'fiscal_city' => trim($data['fiscal_city']),
            'fiscal_province' => SpanishIds::provinceForPostalCode($data['fiscal_postal_code']), 'fiscal_country' => 'ES',
        ]);
        $track('perfil', $profile);
        // Consent: separate from the data, recorded as such (date, text version, where and how).
        $profile->forceFill([
            'privacy_consent_at' => now(), 'privacy_consent_version' => OwnerProfile::CONSENT_VERSION, 'consent_source' => 'formulario',
            'consent_evidence' => __('propietarios.formulario.evidencia', ['url' => self::PRIVACY_URL, 'ip' => $ip ?? '—', 'agent' => mb_strimwidth((string) $userAgent, 0, 200, '…')]),
        ])->save();

        $city = City::query()->where('name', trim($data['property_city']))->first();
        $property = $intake->property;
        if ($property === null) {
            $property = OwnerPropertyAction::create($party, ['address' => trim($data['property_address']), 'postal_code' => trim($data['property_postal_code']),
                'city_id' => $city?->getKey(), 'property_type' => 'apartment', 'deal_type' => 'rent'], (int) ($intake->sent_by ?? $party->created_by ?? 0));
            $changed[] = 'inmueble.alta';
        } else {
            $property->fill(['address' => trim($data['property_address']), 'postal_code' => trim($data['property_postal_code'])]
                + ($city !== null ? ['city_id' => $city->getKey(), 'region_id' => $city->region_id] : []));
            $track('inmueble', $property);
        }
        $terms = PropertyTerms::query()->firstOrNew(['property_id' => $property->getKey()], ['team_id' => $property->team_id]);
        $terms->fill(['cadastral_reference' => PropertyTerms::normalizeCadastral($data['cadastral_reference']), 'expenses_included' => trim($data['expenses_included'])]
            + (self::rentAlreadySet($intake) ? [] : array_intersect_key($data, array_flip(['rent_mode', 'rent_fixed', 'rent_min', 'rent_max']))));
        $track('inmueble', $terms);

        $instruction = $intake->instruction
            ?? Instruction::query()->where('property_id', $property->getKey())->where('party_id', $party->getKey())->latest('id')->first();
        $intake->forceFill([
            'property_id' => $property->getKey(), 'instruction_id' => $instruction?->getKey(), 'used_at' => now(),
            'answers' => array_diff_key($data, ['privacy' => 1]), 'changed_fields' => array_values(array_unique($changed)),
            'privacy_accepted_at' => now(), 'privacy_version' => OwnerProfile::CONSENT_VERSION,
            'withdrawal_informed_at' => now(), 'early_start_requested' => (bool) ($data['early_start'] ?? false),
        ])->save();

        OwnerProfile::log($party, 'owner_form_completed', ['fields' => $intake->changed_fields, 'property' => $property->reference(),
            'early_start' => $intake->early_start_requested]);
    }

    /** The owner contract for signature (simulated or real, as the server is set), or a notice to the team. */
    private static function sign(OwnerIntake $intake): void
    {
        $template = self::template();
        if ($template === null) {
            $intake->forceFill(['outcome' => 'sin_plantilla', 'outcome_detail' => null])->save();
            self::notifyTeam($intake, __('propietarios.formulario.aviso_sin_plantilla_titulo', ['name' => $intake->party->name]), __('propietarios.formulario.aviso_sin_plantilla'));

            return;
        }
        try {
            $party = $intake->party()->first();
            $property = $intake->property()->first();
            $instruction = $intake->instruction()->first();
            $ctx = Signing::context($party, $property, $instruction);
            // The owner signs at a distance: the signing code goes to the mobile they gave (SMS).
            $ownerRoles = collect((array) $template->roles)->where('from', 'owner')->pluck('key')->all();
            $signers = array_map(fn (array $s): array => in_array($s['role'], $ownerRoles, true) && filled($s['phone'])
                ? ['require_phone_2fa' => true] + $s : $s, Signing::defaultSigners($template, $ctx, null));
            $request = Signing::make()->send([
                'template_id' => $template->getKey(), 'title' => $template->name.' · '.$property?->reference(),
                'party_id' => $party->getKey(), 'property_id' => $property?->getKey(), 'instruction_id' => $instruction?->getKey(),
                'values' => Signing::prefill($template, $ctx)['values'], 'signers' => $signers,
            ], $intake->sent_by);
            $intake->forceFill(['outcome' => 'firma_enviada', 'outcome_detail' => null, 'signature_request_id' => $request->getKey()])->save();
            self::notifyTeam($intake, __('propietarios.formulario.aviso_enviado_titulo', ['name' => $party->name]), __('propietarios.formulario.aviso_enviado'));
        } catch (Throwable $e) {
            if (! $e instanceof SigningFailed) {
                report($e);
            }
            $intake->forceFill(['outcome' => 'error_firma', 'outcome_detail' => mb_strimwidth($e->getMessage(), 0, 500, '…')])->save();
            self::notifyTeam($intake, __('propietarios.formulario.aviso_error_titulo', ['name' => $intake->party->name]), __('propietarios.formulario.aviso_error', ['error' => $e->getMessage()]));
        }
    }

    /** The active owner contract form (latest version), if any. */
    public static function template(): ?FormTemplate
    {
        return FormTemplate::query()->where('key', 'like', self::TEMPLATE_KEY.'%')->where('status', 'activo')->orderByDesc('version')->first();
    }

    /** Panel notice to whoever sent the link and to the team's owner, with the owner file and «Preparar documento». */
    private static function notifyTeam(OwnerIntake $intake, string $title, string $body): void
    {
        $team = Team::query()->find($intake->team_id);
        $users = User::query()->whereIn('id', array_filter([$intake->sent_by, $team?->getAttribute('user_id')]))->get();
        $file = rescue(fn () => OwnerResource::getUrl('view', ['record' => $intake->party_id], panel: 'admin', tenant: $team), null, false);
        $prepare = rescue(fn () => SendForSignature::getUrl(['propietario' => $intake->party_id, 'inmueble' => $intake->property_id], panel: 'admin', tenant: $team), null, false);
        foreach ($users as $user) {
            rescue(fn () => Notification::make()->title($title)->body($body)->icon('heroicon-o-clipboard-document-check')->{$intake->outcome === 'firma_enviada' ? 'success' : 'warning'}()
                ->actions(array_values(array_filter([
                    $file ? Action::make('ficha')->label(__('propietarios.formulario.abrir_ficha'))->url($file) : null,
                    $prepare && $intake->outcome !== 'firma_enviada' ? Action::make('preparar')->label(__('Prepare document for signature'))->url($prepare) : null,
                ])))->sendToDatabase($user), report: true);
        }
    }
}
