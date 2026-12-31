<?php

declare(strict_types=1);

namespace App\Owners;

use App\Capture\Mandates;
use App\Collaborators\Collaborations;
use App\Documents\RecordDocument;
use App\Filament\Owners\OwnerPropertyAction;
use App\Filament\Owners\OwnerResource;
use App\Filament\Pages\SendForSignature;
use App\Models\PropertyTerms;
use App\Models\User;
use App\Modules\ClartoModules;
use App\Signing\FormTemplate;
use App\Signing\SignatureRequest;
use App\Signing\Signing;
use App\Signing\SigningFailed;
use App\Signing\TemplateEditor;
use App\Support\Places;
use App\Support\StatusLabel;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Validator as Checked;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Application\CreateParty;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;
use Throwable;

/**
 * «Formulario del propietario»: what the owner (a natural person or a company) fills in through their short link, and what happens on sending: with a
 * «Link de registro» their file is created (marked for review), otherwise it is updated; the property (a new one is a
 * draft for the team to complete) and its mandate are updated too, every change recorded in the owner's history; the
 * privacy consent is recorded (no withdrawal notice: not a distance contract, the e-signature only saves paper), and the owner contract for a natural person
 * goes out for signature (a company's: signed by its representative, or by both when the directors act jointly). With
 * no active form nothing is sent: the request is left ready and the team is told.
 *
 * One page and one form for both kinds of owner: person_type is the selector and the company fields are shown for «juridica».
 */
final class OwnerIntakes
{
    /** Key (prefix) of the owner contract in «Formularios»: «contrato-propietario…»; the company one, «contrato-propietario-juridica…». */
    public const TEMPLATE_KEY = 'contrato-propietario';

    public const PRIVACY_URL = 'https://clarto.es/privacidad';

    /** Catastro's search page (the «CALLE/NÚMERO» tab is chosen by the site, not by the link): help under the cadastral reference. */
    public const CATASTRO_URL = 'https://www1.sedecatastro.gob.es/CYCBienInmueble/OVCBusqueda.aspx';

    /** What can be attached to the form of a mandate (category of RecordDocument), and whose file it is left on. */
    public const FILES = ['dni_nie' => 'party', 'dni_representante' => 'party', 'escritura' => 'property', 'nota_simple' => 'property', 'ibi' => 'property', 'certificado_energetico' => 'property'];

    /** From a public page only PDF and photos, not everything the team can upload. */
    public const FILE_TYPES = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp', 'image/heic', 'image/heif'];

    /** In one sending (PHP's max_file_uploads); all together, under the 64 MB that the server takes. */
    public const MAX_FILES = 20;

    public const MAX_FILES_MB = 60;

    /** Person types the form accepts (the selector shows both). */
    public const PERSON_TYPES_OPEN = ['fisica', 'juridica'];

    /** Document types of a natural person (owner or company representative). */
    public const PERSON_ID_TYPES = OwnerProfile::PERSON_ID_TYPES;

    /** A company representative's fields, after the prefix (representative_ / representative2_). */
    public const REPRESENTATIVE_FIELDS = ['first_name', 'last_name', 'second_last_name', 'tax_id_type', 'tax_id', 'position', 'capacity', 'appointed_at',
        'notary', 'power_protocol', 'power_valid_until', 'email', 'phone'];

    /** A company's own fields (besides tax_id, the fiscal address and the representatives). */
    public const COMPANY_FIELDS = ['legal_name', 'legal_form', 'incorporation_date', 'registered_same_as_fiscal', 'registered_address', 'registered_postal_code',
        'registered_city', 'registered_city_ine', 'registered_province', 'registered_country', 'registry_name', 'registry_volume', 'registry_folio', 'registry_sheet', 'registry_entry', 'board_type'];

    /** Property types an owner can choose (the panel has more; the team adjusts them in the property). */
    public const PROPERTY_TYPES = ['apartment', 'house', 'townhouse', 'villa', 'parking', 'storage', 'commercial', 'land'];

    /** ponytail: a short list of countries for the fiscal address; add more here when an owner needs one. */
    public const COUNTRIES = ['ES', 'PT', 'FR', 'IT', 'DE', 'GB', 'IE', 'NL', 'BE', 'CH', 'AT', 'SE', 'NO', 'DK', 'FI', 'PL', 'RO', 'BG', 'UA', 'RU',
        'US', 'MX', 'AR', 'CO', 'VE', 'EC', 'PE', 'CL', 'UY', 'CU', 'DO', 'BR', 'MA', 'DZ', 'CN'];

    /** Fields the form sends (the controller takes only these). */
    public const FIELDS = ['person_type', 'tax_id_type', 'tax_id', 'first_name', 'last_name', 'second_last_name', 'phone', 'email',
        'fiscal_address', 'fiscal_postal_code', 'fiscal_city', 'fiscal_city_ine', 'fiscal_province', 'fiscal_country',
        'property_type', 'property_address', 'property_postal_code', 'property_city', 'property_city_ine', 'cadastral_reference',
        'rent_mode', 'rent_fixed', 'rent_min', 'rent_max', 'expenses_included', 'iban', 'iban_holder', 'notes', 'privacy', 'holder_type', 'ownership_pct', 'co_owners',
        ...self::COMPANY_FIELDS, ...self::REPRESENTATIVE_INPUTS];

    /** representative_first_name … representative2_phone. */
    public const REPRESENTATIVE_INPUTS = ['representative_first_name', 'representative_last_name', 'representative_second_last_name', 'representative_tax_id_type',
        'representative_tax_id', 'representative_position', 'representative_capacity', 'representative_appointed_at', 'representative_notary',
        'representative_power_protocol', 'representative_power_valid_until', 'representative_email', 'representative_phone',
        'representative2_first_name', 'representative2_last_name', 'representative2_second_last_name', 'representative2_tax_id_type',
        'representative2_tax_id', 'representative2_position', 'representative2_capacity', 'representative2_appointed_at', 'representative2_notary',
        'representative2_power_protocol', 'representative2_power_valid_until', 'representative2_email', 'representative2_phone'];

    /** @return array<string, string> code => name in Spanish («España») */
    /** For the page, in its language. */
    public static function countries(): array
    {
        return collect(self::COUNTRIES)->mapWithKeys(fn (string $c): array => [$c => (string) self::countryName($c, app()->getLocale())])
            ->sort(fn (string $a, string $b): int => strcoll($a, $b))->all();
    }

    /** In Spanish unless asked: it goes into the contract. */
    public static function countryName(?string $code, string $locale = 'es'): ?string
    {
        return blank($code) ? null : (\Locale::getDisplayRegion('-'.strtoupper((string) $code), $locale) ?: strtoupper((string) $code));
    }

    /** @return array<string, string> */
    public static function propertyTypes(): array
    {
        return collect(self::PROPERTY_TYPES)->mapWithKeys(fn (string $k): array => [$k => StatusLabel::propertyType($k, Property::TYPES[$k] ?? $k)])->all();
    }

    /**
     * What the form shows on opening: what the panel already knows of this owner, for them to check. Never the team's
     * notes nor the IBAN in clear (only masked, in «iban_masked»).
     *
     * @return array<string, mixed>
     */
    public static function defaults(OwnerIntake $intake): array
    {
        $party = $intake->party;
        $profile = $party ? OwnerProfile::query()->where('party_id', $party->getKey())->first() : null;
        $property = $intake->property;
        $terms = $property?->clartoTerms;
        $company = $profile?->person_type === 'juridica';
        $name = $company ? (string) $profile->legal_name : trim(implode(' ', array_filter([$profile?->first_name, $profile?->last_name, $profile?->second_last_name])));
        $date = fn ($d): ?string => $d instanceof \DateTimeInterface ? $d->format('Y-m-d') : null;
        $companyData = $profile === null ? [] : collect([...self::COMPANY_FIELDS, ...self::REPRESENTATIVE_INPUTS])
            ->mapWithKeys(fn (string $f): array => [$f => $profile->{$f} instanceof \DateTimeInterface ? $date($profile->{$f}) : $profile->{$f}])->all();

        return array_filter($companyData + [
            'person_type' => $profile?->person_type ?? 'fisica',
            'tax_id_type' => in_array($profile?->tax_id_type, [...self::PERSON_ID_TYPES, 'cif'], true) ? $profile->tax_id_type : ($company ? 'cif' : 'nif'),
            'tax_id' => $profile?->tax_id, 'first_name' => $profile?->first_name, 'last_name' => $profile?->last_name, 'second_last_name' => $profile?->second_last_name,
            'phone' => $party?->phone, 'email' => $party?->email,
            'fiscal_address' => $profile?->fiscal_address, 'fiscal_postal_code' => $profile?->fiscal_postal_code, 'fiscal_city' => $profile?->fiscal_city,
            'fiscal_city_ine' => $profile?->fiscal_city_ine, 'fiscal_province' => $profile?->fiscal_province, 'fiscal_country' => $profile?->fiscal_country ?: 'ES',
            'property_type' => in_array($property?->property_type, self::PROPERTY_TYPES, true) ? $property->property_type : null,
            'property_address' => $property?->address, 'property_postal_code' => $property?->postal_code, 'property_city' => Places::cityName($property?->city), 'property_city_ine' => $property?->city?->ine_code,
            'cadastral_reference' => $terms?->cadastral_reference, 'expenses_included' => $terms?->expenses_included,
            'iban_holder' => $profile?->iban_holder ?: ($name !== '' ? $name : null),
            'iban_masked' => SpanishIds::maskIban($profile?->iban),
            'holder_type' => $profile?->holder_type, 'ownership_pct' => $profile?->ownership_pct, 'co_owners' => array_values($profile?->coOwners() ?? []),
        ], fn ($v): bool => filled($v)) + array_filter(Mandates::known($intake), fn ($v): bool => filled($v));
    }

    /** CLARTO already set the rent of this property: the owner is not asked for it. */
    public static function rentAlreadySet(OwnerIntake $intake): bool
    {
        return filled($intake->property?->clartoTerms?->rent_mode);
    }

    public static function hasIban(OwnerIntake $intake): bool
    {
        return $intake->party_id !== null && filled(OwnerProfile::query()->where('party_id', $intake->party_id)->value('iban'));
    }

    /**
     * Validates and applies a sending. On errors nothing changes except the failed-attempts counter.
     *
     * @param  array<string, mixed>  $input
     * @param  ?User  $team  who of the team fills it in with what the owner has told them: the owner accepts nothing then
     * @return array{ok: bool, errors: list<string>}
     */
    public static function submit(OwnerIntake $intake, array $input, ?string $ip = null, ?string $userAgent = null, ?string $code = null, ?User $team = null): array
    {
        return Cache::lock('propietario-formulario:'.$intake->getKey(), 60)->block(20, function () use ($intake, $input, $ip, $userAgent, $code, $team): array {
            $intake->refresh();
            if ($intake->state() !== 'activo') {
                return ['ok' => false, 'errors' => [__('propietarios.formulario.estado_'.$intake->state())]];
            }
            // The rows for more owners that were left empty are not owners.
            $input['co_owners'] = array_values(array_filter((array) ($input['co_owners'] ?? []), fn ($row): bool => is_array($row) && array_filter(array_diff_key($row, ['type' => 1]), filled(...)) !== []));
            $rules = ($team === null ? [] : ['privacy' => ['exclude']]) + self::rules($intake, $input);
            $validator = Validator::make($input, $rules, [], self::attributes());
            if ($validator->fails() && ($errors = self::stopping($intake, $input, $validator)) !== []) {
                $intake->increment('failed_attempts');
                if (in_array(__('propietarios.formulario.nif_otro'), $validator->errors()->all(), true)) {
                    Mandates::blocked($intake);
                }

                return ['ok' => false, 'errors' => $errors];
            }
            $review = $validator->errors()->isEmpty() ? [] : self::toReview($input, $rules);
            $data = $review === [] ? $validator->validated() : self::asWritten($validator, $rules);

            // The owner saw the page in their language; the file, the team's notices and the contract are in Spanish.
            $locale = app()->getLocale();
            app()->setLocale('es');
            try {
                DB::transaction(fn () => self::apply($intake, $data, $ip, $userAgent, $code, $team === null ? $locale : 'es', $team, $review !== []));   // the team's language is not the owner's
                $intake->refresh();
                if (! Mandates::received($intake, $review)) {   // a home of «Captación automatizada»: its terms are already agreed
                    $intake->isSale() ? self::handOverSale($intake, $review) : self::sign($intake);
                }
            } finally {
                app()->setLocale($locale);
            }

            return ['ok' => true, 'errors' => []];
        });
    }

    public static function takesFiles(OwnerIntake $intake): bool
    {
        return $intake->isSale() && ClartoModules::enabled(ClartoModules::DOCUMENTOS);
    }

    /**
     * The papers that came with a form already taken: each one to the file of the owner or of the home. They help and
     * hold nobody up: one that cannot be kept is told to whoever sends it and to whoever carries the mandate.
     *
     * @param  array<array-key, mixed>  $files  category => files
     * @return list<string> names of the ones not kept
     */
    public static function attach(OwnerIntake $intake, array $files, ?User $team = null): array
    {
        if ($files === [] || ! self::takesFiles($intake)) {
            return [];
        }
        $kept = 0;
        $left = [];
        foreach (array_intersect_key(self::FILES, $files) as $category => $whose) {
            foreach (Arr::wrap($files[$category]) as $file) {
                if (! $file instanceof UploadedFile) {
                    continue;
                }
                $name = mb_substr($file->getClientOriginalName(), -200);
                rescue(fn (): bool => self::keepFile($intake, $file, $name, $category, $whose, $team), false) ? $kept++ : $left[] = $name;
            }
        }
        if ($kept > 0) {
            OwnerProfile::log($intake->party, 'owner_files', ['count' => $kept]);
        }
        if ($left !== []) {
            $locale = app()->getLocale();
            app()->setLocale('es');
            try {
                Mandates::forIntake($intake) !== null ? Mandates::filesLeft($intake, $left)
                    : self::notifyTeam($intake, __('captacion.formulario.archivos_titulo'), __('captacion.formulario.archivos_aviso', ['archivos' => mb_strimwidth(implode(', ', $left), 0, 500, '…')]));
            } finally {
                app()->setLocale($locale);
            }
        }

        return $left;
    }

    private static function keepFile(OwnerIntake $intake, UploadedFile $file, string $name, string $category, string $whose, ?User $team): bool
    {
        if (Validator::make(['file' => $file], ['file' => ['file', 'mimetypes:'.implode(',', self::FILE_TYPES), 'max:'.RecordDocument::MAX_KB]])->fails()) {
            return false;
        }
        $path = (string) $file->store(RecordDocument::folder($intake->team_id), RecordDocument::DISK);
        try {
            $document = RecordDocument::keep($path, $name, ['team_id' => $intake->team_id, $whose.'_id' => $intake->getAttribute($whose.'_id'), 'category' => $category, 'created_by' => $team?->getKey()]);
        } finally {
            if (! isset($document) && $path !== '') {
                Storage::disk(RecordDocument::DISK)->delete($path);
            }
        }

        return $document !== null;
    }

    /**
     * The form of a sale helps to prepare the papers and holds nobody up: it is taken as it comes, and whoever carries
     * it is told what to look at. Only without knowing who they are and which home it is, without
     * their acceptance, or with a document that is on somebody else's file, it is not. Any other form has to be complete.
     *
     * @param  array<string, mixed>  $input
     * @return list<string> why it cannot be taken
     */
    private static function stopping(OwnerIntake $intake, array $input, Checked $validator): array
    {
        $errors = $validator->errors();
        if (! $intake->isSale() || count($input['co_owners']) > self::coOwnerRows($intake)) {
            return $errors->all();
        }
        $essential = preg_grep('/^(person_type|first_name|legal_name|property_address|privacy|co_owners\.\d+\.name)$/', $errors->keys());

        return array_values(array_unique([...array_intersect($errors->all(), [__('propietarios.formulario.nif_otro')]), ...Arr::flatten(Arr::only($errors->messages(), $essential))]));
    }

    /**
     * What somebody of the team has to look at in what the owner sent, in the team's language.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $rules
     * @return list<string>
     */
    private static function toReview(array $input, array $rules): array
    {
        $locale = app()->getLocale();
        app()->setLocale('es');
        try {
            $out = [];
            foreach (Validator::make($input, $rules, [], self::attributes())->errors()->messages() as $key => $messages) {
                $whose = preg_match('/^co_owners\.(\d+)\./', $key, $m) === 1 ? __('captacion.formulario.titular', ['n' => (int) $m[1] + 2]).': ' : '';
                $out[] = $whose.implode(' ', $messages);
            }

            return $out;
        } finally {
            app()->setLocale($locale);
        }
    }

    /**
     * What they sent, with what is wrong in it: a text stays as they wrote it, for somebody to correct it; anything else is left blank.
     *
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private static function asWritten(Checked $validator, array $rules): array
    {
        $data = Arr::only($validator->getData(), array_keys($rules));
        foreach (array_diff($validator->errors()->keys(), ['co_owners']) as $key) {
            $value = Arr::get($data, $key);
            $text = is_string($value) && in_array('string', $rules[preg_replace('/\.\d+\./', '.*.', $key)] ?? [], true);
            Arr::set($data, $key, $text ? mb_substr(trim($value), 0, 255) : null);
        }
        $data['fiscal_country'] ??= 'ES';

        return $data + array_fill_keys(array_filter(array_keys($rules), fn (string $key): bool => ! str_contains($key, '.')), null);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function rules(OwnerIntake $intake, array $input): array
    {
        // A sale only asks for the owner and the location, never the account (that is for rent): what the agency sets is not taken from the form.
        $sale = $intake->isSale();
        $rentSet = self::rentAlreadySet($intake);
        $spain = strtoupper((string) ($input['fiscal_country'] ?? 'ES')) === 'ES';
        // A document already on another owner's file of the team (unique): the team has to look at it, not the form.
        $taken = fn ($v): bool => ! OwnerProfile::query()->where('team_id', $intake->team_id)
            ->when($intake->party_id !== null, fn ($q) => $q->where('party_id', '!=', $intake->party_id))
            ->where('tax_id', SpanishIds::normalize($v))->exists();
        $check = fn (callable $valid, string $message): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($valid, $message): void {
            if (filled($value) && ! $valid($value)) {
                $fail(__($message));
            }
        };
        $spanishPostcode = $check(fn ($v): bool => SpanishIds::provinceForPostalCode($v) !== null, 'propietarios.validation.postal_code');
        // A Spanish town: a municipality of the INE's list in the province of its postcode (chosen from the list or written).
        $municipality = fn (string $prefix): \Closure => function (string $attribute, mixed $value, \Closure $fail) use ($input, $prefix): void {
            [$official, $error] = Places::official((string) $value, $input[$prefix.'_city_ine'] ?? null, $input[$prefix.'_postal_code'] ?? null);
            if ($official === null && $error !== null) {
                $fail($error);
            }
        };
        $ine = ['nullable', 'regex:/^\d{5}$/'];
        $money = ['numeric', 'min:1', 'max:99999999'];
        $company = ($input['person_type'] ?? null) === 'juridica';
        $person = 'exclude_if:person_type,juridica';   // a natural person's own fields, dropped for a company

        return [
            'person_type' => ['required', 'in:'.implode(',', self::PERSON_TYPES_OPEN)],
            'tax_id_type' => ['required', 'in:'.($company ? 'cif' : implode(',', self::PERSON_ID_TYPES))],
            'tax_id' => ['required', 'string', 'max:20',
                $check(fn ($v): bool => SpanishIds::isValidId((string) ($input['tax_id_type'] ?? ''), $v), 'propietarios.formulario.'.($company ? 'cif_invalido' : 'documento_invalido')),
                $check($taken, 'propietarios.formulario.nif_otro')],
            'first_name' => [$person, 'required', 'string', 'max:200'],
            'last_name' => [$person, 'required', 'string', 'max:200'],
            'second_last_name' => [$person, 'nullable', 'string', 'max:200'],
            ...($company ? self::companyRules($input, $check, $spanishPostcode, $municipality) : []),
            'phone' => ['required', 'string', 'max:30', $check([SpanishIds::class, 'isValidPhone'], 'propietarios.validation.phone')],
            'email' => ['required', 'string', 'max:255', $check([SpanishIds::class, 'isValidEmail'], 'propietarios.validation.email')],
            'fiscal_address' => ['required', 'string', 'max:255'],
            'fiscal_postal_code' => $spain ? ['required', 'string', $spanishPostcode] : ['required', 'string', 'max:12'],
            'fiscal_city' => ['required', 'string', 'max:120', ...($spain ? [$municipality('fiscal')] : [])],
            'fiscal_city_ine' => $spain ? $ine : ['exclude'],
            'fiscal_province' => $spain ? ['nullable', 'string', 'max:120'] : ['required', 'string', 'max:120'],
            'fiscal_country' => ['required', 'in:'.implode(',', self::COUNTRIES)],
            'property_type' => ['required', 'in:'.implode(',', self::PROPERTY_TYPES)],
            'property_address' => ['required', 'string', 'max:255'],
            'property_postal_code' => ['required', 'string', $spanishPostcode],
            'property_city' => ['required', 'string', 'max:120', $municipality('property')],
            'property_city_ine' => $ine,
            'cadastral_reference' => ['required', 'string', 'max:30', $check([PropertyTerms::class, 'isValidCadastral'], 'propietarios.validation.cadastral_reference')],
            ...$sale ? array_fill_keys(['rent_mode', 'rent_fixed', 'rent_min', 'rent_max', 'expenses_included', 'notes'], ['exclude']) : [
                'rent_mode' => $rentSet ? ['prohibited'] : ['required', 'in:'.implode(',', PropertyTerms::RENT_MODES)],
                'rent_fixed' => $rentSet ? ['prohibited'] : ['nullable', 'required_if:rent_mode,fija', ...$money],
                'rent_min' => $rentSet ? ['prohibited'] : ['nullable', 'required_if:rent_mode,negociable', ...$money, 'lte:rent_max'],
                'rent_max' => $rentSet ? ['prohibited'] : ['nullable', 'required_if:rent_mode,negociable', ...$money],
                'expenses_included' => ['required', 'string', 'max:500'],
                'notes' => ['nullable', 'string', 'max:2000'],
            ],
            // Where the future tenant pays the owner: asked once; with one already on file, blank keeps it.
            'iban' => $sale ? ['exclude'] : [self::hasIban($intake) ? 'nullable' : 'required', 'string', 'max:42', $check([SpanishIds::class, 'isValidIban'], 'propietarios.validation.iban')],
            'iban_holder' => $sale ? ['exclude'] : ['nullable', 'string', 'max:200'],   // blank: the owner
            // A sale mandate is signed by every owner.
            ...! $sale || $company ? array_fill_keys(['holder_type', 'ownership_pct', 'co_owners'], ['exclude']) : [
                'holder_type' => ['nullable', 'in:'.implode(',', OwnerProfile::HOLDER_TYPES)],
                'ownership_pct' => ['nullable', 'numeric', 'min:0.01', 'max:100'],
                'co_owners' => ['array', 'max:'.self::coOwnerRows($intake), self::holders($input)],
                'co_owners.*.type' => ['nullable', 'in:'.implode(',', OwnerProfile::HOLDER_TYPES)],
                'co_owners.*.share' => ['nullable', 'numeric', 'min:0.01', 'max:100'],
                'co_owners.*.name' => ['required', 'string', 'max:200'],
                'co_owners.*.tax_id' => ['required', 'string', 'max:20', $check([SpanishIds::class, 'isValidPersonId'], 'propietarios.formulario.documento_invalido')],
                'co_owners.*.email' => ['required', 'string', 'max:255', $check([SpanishIds::class, 'isValidEmail'], 'propietarios.validation.email')],
                'co_owners.*.phone' => ['nullable', 'string', 'max:30', $check([SpanishIds::class, 'isValidPhone'], 'propietarios.validation.phone')],
            ],
            'privacy' => ['accepted'],
        ];
    }

    /**
     * All the holders together, as in the owner's file.
     *
     * @param  array<string, mixed>  $input
     */
    private static function holders(array $input): \Closure
    {
        return function (string $attribute, mixed $value, \Closure $fail) use ($input): void {
            foreach (OwnerProfile::holderProblems(OwnerProfile::cleanCoOwners((array) $value), $input['tax_id'] ?? null, $input['holder_type'] ?? null, (float) ($input['ownership_pct'] ?? 0)) as $problem) {
                $fail($problem);
            }
        };
    }

    /** How many more owners the form has room for: as many as the contracts, or those already on the file. */
    public static function coOwnerRows(OwnerIntake $intake): int
    {
        return max(7, count(OwnerProfile::query()->where('party_id', $intake->party_id)->first()?->coOwners() ?? []));
    }

    /**
     * What the owner has said of the others, on what the file knew of each one, told by their document.
     *
     * @param  list<array<string, ?string>>  $rows
     * @return list<array<string, mixed>>
     */
    private static function mergeCoOwners(OwnerProfile $profile, array $rows): array
    {
        $known = array_column($profile->coOwners(), null, 'tax_id');

        return array_map(fn (array $row): array => Arr::only($row, ['name', 'tax_id', 'email', 'phone', 'type', 'share']) + (filled($row['tax_id'] ?? null) ? $known[SpanishIds::normalize($row['tax_id'])] ?? [] : []), $rows);
    }

    /**
     * A company: legal name and form, registered office (when not the fiscal one), registry entry, governing body and
     * representative(s), each with the e-mail and mobile the signing request goes to.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function companyRules(array $input, \Closure $check, \Closure $spanishPostcode, \Closure $municipality): array
    {
        $sameOffice = filter_var($input['registered_same_as_fiscal'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $officeInSpain = strtoupper((string) ($input['registered_country'] ?? 'ES')) === 'ES';
        $rules = [
            'legal_name' => ['required', 'string', 'max:200'],
            'legal_form' => ['required', 'in:'.implode(',', OwnerProfile::LEGAL_FORMS)],
            'incorporation_date' => ['nullable', 'date', 'before_or_equal:today', 'after:1800-01-01'],
            'registered_same_as_fiscal' => ['nullable', 'boolean'],
            'registered_address' => $sameOffice ? ['exclude'] : ['required', 'string', 'max:255'],
            'registered_postal_code' => $sameOffice ? ['exclude'] : ($officeInSpain ? ['required', 'string', $spanishPostcode] : ['required', 'string', 'max:12']),
            'registered_city' => $sameOffice ? ['exclude'] : ['required', 'string', 'max:120', ...($officeInSpain ? [$municipality('registered')] : [])],
            'registered_city_ine' => $sameOffice || ! $officeInSpain ? ['exclude'] : ['nullable', 'regex:/^\d{5}$/'],
            'registered_province' => $sameOffice ? ['exclude'] : ($officeInSpain ? ['nullable', 'string', 'max:120'] : ['required', 'string', 'max:120']),
            'registered_country' => $sameOffice ? ['exclude'] : ['required', 'in:'.implode(',', self::COUNTRIES)],
            'registry_name' => ['nullable', 'string', 'max:150'],
            'registry_volume' => ['nullable', 'string', 'max:20'],
            'registry_folio' => ['nullable', 'string', 'max:20'],
            'registry_sheet' => ['nullable', 'string', 'max:30'],
            'registry_entry' => ['nullable', 'string', 'max:20'],
            'board_type' => ['required', 'in:'.implode(',', OwnerProfile::BOARD_TYPES)],
        ];
        $prefixes = ($input['board_type'] ?? null) === 'mancomunados' ? OwnerProfile::REPRESENTATIVES : ['representative'];
        foreach ($prefixes as $p) {
            $attorney = ($input[$p.'_capacity'] ?? null) === 'apoderado';
            $rules += [
                $p.'_first_name' => ['required', 'string', 'max:200'],
                $p.'_last_name' => ['required', 'string', 'max:200'],
                $p.'_second_last_name' => ['nullable', 'string', 'max:200'],
                $p.'_tax_id_type' => ['required', 'in:'.implode(',', self::PERSON_ID_TYPES)],
                $p.'_tax_id' => ['required', 'string', 'max:20',
                    $check(fn ($v): bool => SpanishIds::isValidId((string) ($input[$p.'_tax_id_type'] ?? ''), $v), 'propietarios.formulario.documento_invalido')],
                $p.'_position' => ['required', 'string', 'max:100'],
                $p.'_capacity' => ['required', 'in:'.implode(',', OwnerProfile::CAPACITIES)],
                $p.'_appointed_at' => [$attorney ? 'required' : 'nullable', 'date', 'before_or_equal:today'],
                $p.'_notary' => $attorney ? ['required', 'string', 'max:150'] : ['exclude'],
                $p.'_power_protocol' => $attorney ? ['required', 'string', 'max:30'] : ['exclude'],
                $p.'_power_valid_until' => $attorney ? ['nullable', 'date', 'after_or_equal:today'] : ['exclude'],
                $p.'_email' => ['required', 'string', 'max:255', $check([SpanishIds::class, 'isValidEmail'], 'propietarios.validation.email')],
                $p.'_phone' => ['required', 'string', 'max:30', $check([SpanishIds::class, 'isValidPhone'], 'propietarios.validation.phone')],
            ];
        }

        return $rules;
    }

    /** @return array<string, string> */
    private static function attributes(): array
    {
        $representative = fn (string $f): string => '«'.__('propietarios.fields.rep_'.preg_replace('/^representative2?_/', '', $f)).'»'
            .(str_starts_with($f, 'representative2_') ? ' '.__('propietarios.formulario.del_segundo') : ' '.__('propietarios.formulario.del_representante'));

        return collect(self::FIELDS)->mapWithKeys(fn (string $f): array => [$f => str_starts_with($f, 'representative')
            ? $representative($f)
            : (in_array($f, self::COMPANY_FIELDS, true) ? '«'.__('propietarios.fields.'.$f).'»' : '«'.__('propietarios.formulario.campo.'.$f).'»')])
            ->merge(collect(['name' => 'captacion.formulario.nombre', 'tax_id' => 'captacion.formulario.documento', 'email' => 'propietarios.formulario.campo.email', 'phone' => 'propietarios.formulario.campo.phone',
                'type' => 'propietarios.fields.holder_type', 'share' => 'propietarios.fields.ownership_pct'])
                ->mapWithKeys(fn (string $label, string $f): array => ['co_owners.*.'.$f => '«'.__($label).'»']))
            ->merge(['holder_type' => '«'.__('propietarios.fields.holder_type').'»', 'ownership_pct' => '«'.__('propietarios.fields.ownership_pct').'»'])->all();
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  bool  $partial  it came with something missing: what was left blank does not erase what the file knew
     */
    private static function apply(OwnerIntake $intake, array $data, ?string $ip, ?string $userAgent, ?string $code = null, string $locale = 'es', ?User $team = null, bool $partial = false): void
    {
        $changed = [];
        $track = function (string $prefix, Model $model) use (&$changed, $partial): void {
            foreach (array_keys($model->getDirty()) as $field) {
                if ($partial && blank($model->getAttribute($field)) && filled($model->getOriginal($field))) {
                    $model->setAttribute($field, $model->getOriginal($field));

                    continue;
                }
                if (! in_array($field, ['updated_at', 'created_at', 'property_id', 'team_id'], true)) {
                    $changed[] = $prefix.'.'.$field;
                }
            }
            $model->save();
        };
        $t = fn (?string $v): ?string => filled($v) ? trim((string) $v) : null;
        $company = $data['person_type'] === 'juridica';
        $fullName = $company ? (string) $t($data['legal_name'])
            : implode(' ', array_filter([$t($data['first_name'] ?? null), $t($data['last_name'] ?? null), $t($data['second_last_name'] ?? null)]));
        $actor = (int) ($intake->sent_by ?? 0);

        // «Link de registro»: the owner's file is created now (type vendor, like «Crear propietario»).
        $party = $intake->party;
        if ($party === null) {
            $party = app(CreateParty::class)->handle($intake->team_id, $actor, ['name' => $fullName, 'type' => 'vendor', 'metadata' => ['origen' => 'Link de registro']]);
            $intake->forceFill(['party_id' => $party->getKey()])->save();
            $changed[] = 'propietario.alta';
        }
        $party->fill(['name' => $fullName, 'email' => filled($data['email']) ? strtolower((string) $t($data['email'])) : $party->email, 'phone' => $t($data['phone']) ?? $party->phone]);
        $track('propietario', $party);

        $country = strtoupper((string) $data['fiscal_country']);
        // Spanish towns in the INE's standard form: official name and code, the province from the code.
        foreach (['fiscal' => $country === 'ES', 'property' => true,
            'registered' => $company && ! filter_var($data['registered_same_as_fiscal'] ?? false, FILTER_VALIDATE_BOOLEAN) && strtoupper((string) ($data['registered_country'] ?? '')) === 'ES'] as $prefix => $spanish) {
            [$official] = $spanish ? Places::official($data[$prefix.'_city'] ?? null, $data[$prefix.'_city_ine'] ?? null, $data[$prefix.'_postal_code'] ?? null) : [null];
            $data[$prefix.'_city_ine'] = $official['ine'] ?? null;
            $data[$prefix.'_city'] = $official['nombre'] ?? ($data[$prefix.'_city'] ?? null);
        }
        $profile = OwnerProfile::for($party, 'formulario');
        $profile->fill([
            'person_type' => $data['person_type'], 'tax_id_type' => $data['tax_id_type'], 'tax_id' => $data['tax_id'],
            'fiscal_address' => $t($data['fiscal_address']), 'fiscal_postal_code' => $t($data['fiscal_postal_code']), 'fiscal_city' => $t($data['fiscal_city']), 'fiscal_city_ine' => $data['fiscal_city_ine'],
            'fiscal_province' => $country === 'ES' ? (Places::province($data['fiscal_city_ine']) ?? SpanishIds::provinceForPostalCode($data['fiscal_postal_code'])) : $t($data['fiscal_province'] ?? null),
            'fiscal_country' => $country,
        ]);
        if ($company) {   // the company's data; its representatives' parts compose their names (OwnerProfile::saving)
            $profile->fill(array_map(fn ($v) => is_string($v) ? $t($v) : $v, array_intersect_key($data, array_flip([...self::COMPANY_FIELDS, ...self::REPRESENTATIVE_INPUTS]))));
            $profile->registered_same_as_fiscal = (bool) ($data['registered_same_as_fiscal'] ?? false);
            if ($profile->registered_same_as_fiscal) {
                $profile->fill(['registered_address' => null, 'registered_postal_code' => null, 'registered_city' => null, 'registered_city_ine' => null, 'registered_province' => null, 'registered_country' => null]);
            } elseif (strtoupper((string) $profile->registered_country) === 'ES') {
                $profile->registered_province = Places::province($profile->registered_city_ine) ?? SpanishIds::provinceForPostalCode($profile->registered_postal_code);
            }
            if ($profile->board_type !== 'mancomunados') {   // a second representative only signs with joint directors
                foreach (array_filter(self::REPRESENTATIVE_INPUTS, fn (string $f): bool => str_starts_with($f, 'representative2_')) as $f) {
                    $profile->{$f} = null;
                }
                $profile->representative2_name = null;
            }
        } else {
            $profile->fill(['first_name' => $t($data['first_name']), 'last_name' => $t($data['last_name']), 'second_last_name' => $t($data['second_last_name'] ?? null)]);
            // Only the form of a sale asks for them. Not naming the others does not take them off the file: that is for the team.
            if (($data['co_owners'] ?? []) !== []) {
                $profile->co_owners = self::mergeCoOwners($profile, $data['co_owners']);
            }
            $profile->fill(array_filter(Arr::only($data, ['holder_type', 'ownership_pct']), filled(...)));
        }
        if (filled($data['iban'] ?? null)) {
            $profile->fill(['iban' => $data['iban'], 'iban_holder' => $t($data['iban_holder'] ?? null) ?? $fullName]);
        } elseif (filled($data['iban_holder'] ?? null) && filled($profile->iban)) {
            $profile->iban_holder = $t($data['iban_holder']);
        }
        if (filled($data['notes'] ?? null)) {   // the owner's own words, after the team's notes, dated
            $profile->notes = trim($profile->notes."\n".__('propietarios.formulario.nota', ['date' => now('Europe/Madrid')->format('d/m/Y'), 'text' => $t($data['notes'])]));
        }
        if ($intake->isRegistration() || in_array('propietario.alta', $changed, true)) {
            $profile->tags = array_values(array_unique([...(array) $profile->tags, __('propietarios.formulario.etiqueta_revisar')]));
        }
        // Filled in English or Turkish: that is their language for every document (rental and sale) until the team changes it.
        if ($locale !== 'es' || blank($profile->preferred_language)) {
            $profile->preferred_language = $locale;
        }
        $track('perfil', $profile);
        // Consent: separate from the data, recorded as such (date, text version, where and how). A new acceptance is
        // added below the earlier ones, never in their place. Nobody of the team can give it for the owner.
        $consent = $team === null ? self::consentRecord($intake, $ip, $userAgent, $code, $locale) : null;
        if ($consent !== null) {
            $profile->forceFill([
                'privacy_consent_at' => now(), 'privacy_consent_version' => OwnerProfile::CONSENT_VERSION, 'consent_source' => 'formulario',
                'consent_evidence' => implode("\n\n", array_filter([trim((string) $profile->consent_evidence), self::consentSummary($consent)])),
            ])->save();
        }

        $city = Places::city($t($data['property_city']), $t($data['property_postal_code']), ine: $data['property_city_ine']);   // the INE municipality, found or created
        $property = $intake->property ?? Mandates::sameHome($intake, $party, (string) $data['cadastral_reference']);
        if ($property === null) {   // a draft: the team completes photos, features and price before publishing
            $property = OwnerPropertyAction::create($party, ['address' => $t($data['property_address']), 'postal_code' => $t($data['property_postal_code']),
                'city_id' => $city?->getKey(), 'property_type' => $data['property_type'] ?? null, 'deal_type' => $intake->isSale() ? 'sale' : 'rent'], $actor);
            $changed[] = 'inmueble.alta';
        } else {
            $property->fill(['address' => $t($data['property_address']), 'postal_code' => $t($data['property_postal_code'])]
                + (isset($data['property_type']) ? ['property_type' => $data['property_type']] : [])
                + ($city !== null ? ['city_id' => $city->getKey(), 'region_id' => $city->region_id] : []));
            $track('inmueble', $property);
        }
        $terms = PropertyTerms::query()->firstOrNew(['property_id' => $property->getKey()], ['team_id' => $property->team_id]);
        $terms->fill(['cadastral_reference' => PropertyTerms::normalizeCadastral((string) $data['cadastral_reference'])]
            + ($intake->isSale() ? [] : ['expenses_included' => $t($data['expenses_included'])])
            + ($intake->isSale() || self::rentAlreadySet($intake) ? [] : array_intersect_key($data, array_flip(['rent_mode', 'rent_fixed', 'rent_min', 'rent_max']))));
        $track('inmueble', $terms);

        $instruction = $intake->instruction
            ?? Instruction::query()->where('property_id', $property->getKey())->where('party_id', $party->getKey())->latest('id')->first();
        $intake->forceFill([
            'property_id' => $property->getKey(), 'instruction_id' => $instruction?->getKey(), 'used_at' => now(),
            // Evidence of what was sent, but never the IBAN in clear (it only lives encrypted in the file).
            'answers' => ($intake->isSale() ? [] : ['iban' => SpanishIds::maskIban($data['iban'] ?? null)]) + array_diff_key($data, ['privacy' => 1, 'iban' => 1]),
            'changed_fields' => array_values(array_unique($changed)),
            'privacy_accepted_at' => $consent === null ? null : now(), 'privacy_version' => $consent === null ? null : OwnerProfile::CONSENT_VERSION, 'locale' => $locale, 'consent' => $consent,
        ])->save();

        OwnerProfile::log($party, 'owner_form_completed', ['fields' => $intake->changed_fields, 'property' => $property->reference()] + ($team === null ? [] : ['por' => $team->name]));
    }

    /**
     * Proof of consent that stands on its own (RGPD art. 7.1): when (Madrid time), which policy version, through which
     * link and request, who it was sent to and by whom, in which language, the exact texts the owner saw (the privacy
     * summary and the box they ticked) with their SHA-256, the IP and the browser. Kept whole in the request.
     *
     * @return array<string, mixed>
     */
    private static function consentRecord(OwnerIntake $intake, ?string $ip, ?string $userAgent, ?string $code, string $locale): array
    {
        $notice = trans('propietarios.formulario.'.($intake->isSale() ? 'venta.privacidad_resumen' : 'privacidad_resumen'), [], $locale);
        $box = trans('propietarios.formulario.privacidad_acepto', [], $locale).' '.trans('propietarios.formulario.privacidad_enlace', [], $locale).' ('.self::PRIVACY_URL.').';

        return [
            'at' => now('Europe/Madrid')->format('d/m/Y H:i:s T'), 'at_utc' => now('UTC')->toIso8601String(),
            'version' => OwnerProfile::CONSENT_VERSION, 'link' => $code !== null ? '/alta/'.$code : null, 'intake_id' => $intake->getKey(),
            'channel' => $intake->channel, 'sent_to' => $intake->sent_to,
            'sent_by' => $intake->sent_by !== null ? User::query()->find($intake->sent_by)?->name : null,
            'locale' => $locale, 'notice' => $notice, 'checkbox' => $box, 'sha256' => hash('sha256', $notice."\n".$box),
            'privacy_url' => self::PRIVACY_URL, 'ip' => $ip, 'user_agent' => mb_strimwidth((string) $userAgent, 0, 500, '…'),
        ];
    }

    /** The readable lines for «Prueba del consentimiento» in the owner file; the texts themselves stay in the request. */
    private static function consentSummary(array $c): string
    {
        $k = 'propietarios.formulario.evidencia.';
        $sent = $c['channel'] === 'enlace' || $c['sent_to'] === null
            ? __($k.'enlace', ['by' => $c['sent_by'] ?? '—'])
            : __($k.'envio', ['channel' => __($k.'canales.'.$c['channel']), 'to' => $c['sent_to'], 'by' => $c['sent_by'] ?? '—']);

        return implode("\n", [
            __($k.'cuando', ['at' => $c['at'], 'version' => $c['version'], 'language' => __($k.'idiomas.'.$c['locale'])]),
            __($k.'enlace_solicitud', ['link' => $c['link'] ?? '—', 'id' => $c['intake_id']]).' · '.$sent,
            __($k.'texto', ['hash' => $c['sha256'], 'id' => $c['intake_id']]),
            __($k.'origen', ['ip' => $c['ip'] ?? '—', 'agent' => mb_strimwidth((string) $c['user_agent'], 0, 200, '…')]),
        ]);
    }

    /**
     * «Reintentar envío del contrato» (owner file → Contratos): an intake whose contract failed (error_firma) is sent
     * again with what the owner already wrote; a property left without its town takes the one typed in the form.
     * Returns the new outcome.
     *
     * @param  ?string  $contract  what is changed now in the text of the rental contract, as the editor sends it; null leaves it as it was
     */
    public static function retry(OwnerIntake $intake, ?string $contract = null): string
    {
        if ($intake->outcome !== 'error_firma') {
            throw new SigningFailed(__('propietarios.formulario.reintento_no_aplica'));
        }
        $property = $intake->property()->first();
        $typed = trim((string) ($intake->answers['property_city'] ?? ''));
        if ($property !== null && $property->city_id === null && $typed !== '' && ($city = Places::city($typed, $property->postal_code, ine: $intake->answers['property_city_ine'] ?? null)) !== null) {
            $property->forceFill(['city_id' => $city->getKey(), 'region_id' => $city->region_id])->save();
        }
        $capture = Mandates::forIntake($intake);
        if ($capture === null && $intake->isSale()) {   // of a mandate prepared again since: self::sign() is the rental one
            throw new SigningFailed(__('propietarios.formulario.reintento_no_aplica'));
        }
        if ($contract !== null && $capture === null && ($template = self::templateFor($intake)) !== null) {
            $intake->forceFill(['contract_text' => TemplateEditor::own($template, $contract, auth()->id())])->save();
        }
        $capture !== null ? Mandates::retry($capture, auth()->id()) : self::sign($intake);

        return (string) $intake->refresh()->outcome;
    }

    /** The rental contract whoever filled it in would sign. */
    public static function templateFor(OwnerIntake $intake): ?FormTemplate
    {
        return self::template(OwnerProfile::query()->where('party_id', $intake->party_id)->value('person_type') ?? 'fisica');
    }

    /** The owner contract for signature (simulated or real, as the server is set), or a notice to the team. */
    private static function sign(OwnerIntake $intake): void
    {
        $party = $intake->party()->first();
        $profile = OwnerProfile::query()->where('party_id', $party->getKey())->first();
        $personType = $profile?->person_type ?? 'fisica';
        $template = in_array($personType, self::PERSON_TYPES_OPEN, true) ? self::template($personType) : null;
        if ($template === null) {
            $intake->forceFill(['outcome' => 'sin_plantilla', 'outcome_detail' => null])->save();
            self::notifyTeam($intake, __('propietarios.formulario.aviso_sin_plantilla_titulo', ['name' => $party->name]), __('propietarios.formulario.aviso_sin_plantilla'));

            return;
        }
        // Joint directors sign together: the form needs a second owner signer role («from» owner_2), else nothing is sent.
        if ($profile?->board_type === 'mancomunados' && $personType === 'juridica' && collect((array) $template->roles)->where('from', 'owner_2')->isEmpty()) {
            $intake->forceFill(['outcome' => 'sin_plantilla', 'outcome_detail' => 'mancomunados'])->save();
            self::notifyTeam($intake, __('propietarios.formulario.aviso_sin_plantilla_titulo', ['name' => $party->name]), __('propietarios.formulario.aviso_mancomunados'));

            return;
        }
        try {
            [$request, $translation] = self::contract($template, $party, $intake->property()->first(), $intake->instruction()->first(), $intake->sent_by, own: $intake->contract_text);
            $intake->forceFill(['outcome' => 'firma_enviada', 'outcome_detail' => null, 'signature_request_id' => $request->getKey()])->save();
            self::notifyTeam($intake, __('propietarios.formulario.aviso_enviado_titulo', ['name' => $party->name]),
                trim(__('propietarios.formulario.aviso_enviado').' '.$translation));
        } catch (Throwable $e) {
            if (! $e instanceof SigningFailed) {
                report($e);
            }
            $intake->forceFill(['outcome' => 'error_firma', 'outcome_detail' => mb_strimwidth($e->getMessage(), 0, 500, '…')])->save();
            self::notifyTeam($intake, __('propietarios.formulario.aviso_error_titulo', ['name' => $party->name]), __('propietarios.formulario.aviso_error', ['error' => $e->getMessage()]));
        }
    }

    /**
     * An owner's document out for signature, filled in from their file, with its courtesy translation.
     *
     * @param  array<string, ?string>  $more  values that are in no file
     * @param  ?array<string, mixed>  $own  what was changed in its text for this owner (App\Signing\TemplateEditor::own)
     * @return array{0: SignatureRequest, 1: ?string}
     *
     * @throws SigningFailed
     */
    public static function contract(FormTemplate $template, Party $party, ?Property $property, ?Instruction $instruction, ?int $userId, array $more = [], ?string $expires = null, ?array $own = null): array
    {
        if (OwnerProfile::query()->where('party_id', $party->getKey())->value('board_type') === 'mancomunados' && collect((array) $template->roles)->where('from', 'owner_2')->isEmpty()) {
            throw new SigningFailed(__('propietarios.formulario.aviso_mancomunados'));
        }
        // What the document would say of who holds the home has to add up.
        $profile = OwnerProfile::query()->where('party_id', $party->getKey())->first();
        if ($profile !== null && ($wrong = OwnerProfile::holderProblems(array_values($profile->coOwners()), $profile->tax_id, $profile->holder_type, (float) $profile->ownership_pct)) !== []) {
            throw new SigningFailed(implode(' ', $wrong));
        }
        $ctx = Signing::context($party, $property, $instruction);
        $instruction ??= $ctx['_models']['instruction'];
        $signers = collect(Signing::defaultSigners($template, $ctx, null))->keyBy('role');
        // The owners sign at a distance: the signing code goes to the mobile they gave (SMS).
        $owners = OwnerDocuments::ownerRoles($template);
        $signers = collect((array) $template->roles)->pluck('key')->filter(fn (string $role): bool => isset($signers[$role]))
            ->map(fn (string $role): array => in_array($role, $owners, true) && filled($signers[$role]['phone']) ? ['require_phone_2fa' => true] + $signers[$role] : $signers[$role])->values()->all();
        $request = Signing::make()->send([
            'template_id' => $template->getKey(), 'title' => $template->name.' · '.$property?->reference(),
            'party_id' => $party->getKey(), 'property_id' => $property?->getKey(), 'instruction_id' => $instruction?->getKey(),
            'values' => $more + Signing::prefill($template, $ctx)['values'], 'signers' => $signers, 'expires_at' => $expires, 'texto' => $own,
        ], $userId);

        return [$request, OwnerDocuments::courtesyTranslation(OwnerDocuments::locale($party), $userId, $template, $request, $party, $property, $instruction)];
    }

    /**
     * A sale: no contract from the form. The client's responsible (else Susel, App\Owners\Responsible) gets a WhatsApp, the same
     * way as the panel's other internal notices (their number in «Informe semanal → Socios», sent through Comunicaciones),
     * with the property's link to fill in price, fees, exclusivity and term and prepare the contract; the panel notice
     * goes as well. Without that number the notice says so, and the panel notice still reaches them.
     *
     * @param  list<string>  $review  what has to be looked at in what they sent
     */
    private static function handOverSale(OwnerIntake $intake, array $review = []): void
    {
        $review = self::reviewText($review);
        $party = $intake->party()->first();
        $property = $intake->property()->first();
        $responsible = Responsible::forParty($party, $intake->team_id);   // the client's, else Susel
        $url = Collaborations::propertyUrl($property);
        $detail = Responsible::whatsApp($intake->team_id, $responsible,
            implode("\n\n", array_filter([__('propietarios.formulario.venta.whatsapp', ['name' => $party->name, 'ref' => $property->reference(), 'address' => $property->address, 'url' => $url]), $review])),
            'alta-venta:'.$intake->getKey().':whatsapp', $property);
        $intake->forceFill(['outcome' => 'pendiente_agencia', 'outcome_detail' => $detail])->save();
        self::notifyTeam($intake, __('propietarios.formulario.venta.aviso_titulo', ['name' => $party->name]),
            trim(implode(' ', array_filter([__('propietarios.formulario.venta.aviso'), $detail, str_replace("\n", ' ', (string) $review)]))), $url);
    }

    /** @param list<string> $review what has to be looked at in a form taken as it came */
    public static function reviewText(array $review): ?string
    {
        return $review === [] ? null : mb_strimwidth(implode("\n", [__('captacion.formulario.por_revisar'), ...array_map(fn (string $one): string => '- '.$one, $review)]), 0, 1200, '…');
    }

    /** Keys (prefixes) of the owner mandates in «Formularios»: rental (natural person and company) and sale. */
    public const SALE_TEMPLATE_KEY = 'encargo-venta';

    /** Whether that form is an owner's mandate, of rental or sale. */
    public static function isMandate(string $key): bool
    {
        return str_starts_with($key, self::SALE_TEMPLATE_KEY) || str_starts_with($key, self::TEMPLATE_KEY);
    }

    /**
     * A client has just signed an owner mandate (Signing::afterSigned, run once when the request becomes «completada»):
     * a WhatsApp to the client's responsible (else Susel) with the client, the kind of mandate, the property and the
     * link to the client's file. One per request: the key makes a repeated webhook or a second call send nothing.
     */
    public static function mandateSigned(SignatureRequest $request): void
    {
        $key = (string) $request->template_key;
        $kind = str_starts_with($key, self::SALE_TEMPLATE_KEY) ? 'venta' : (str_starts_with($key, self::TEMPLATE_KEY) ? 'alquiler' : null);
        $party = $request->party_id ? Party::query()->find($request->party_id) : null;
        if ($kind === null || $party === null) {
            return;
        }
        $property = $request->property_id ? Property::query()->find($request->property_id) : null;
        $team = Team::query()->find($request->team_id ?? $party->team_id);
        $url = rescue(fn () => OwnerResource::getUrl('view', ['record' => $party->getKey()], panel: 'admin', tenant: $team), url('/admin'), false);
        $body = __('propietarios.responsable.firmado', ['name' => $party->name, 'tipo' => __('propietarios.responsable.tipos.'.$kind), 'url' => $url,
            'inmueble' => $property !== null ? trim($property->reference().' · '.$property->address, ' ·') : __('propietarios.responsable.sin_inmueble')], 'es');
        $problem = Responsible::whatsApp($party->team_id, Responsible::forParty($party), $body, 'encargo-firmado:'.$request->getKey().':whatsapp', $request);
        OwnerProfile::log($party, 'mandate_signed', ['request' => $request->getKey(), 'kind' => $kind, 'whatsapp' => $problem ?? 'enviado']);
    }

    /**
     * The active owner contract form for this person type (latest version), if any: «contrato-propietario…» for a
     * natural person, «contrato-propietario-juridica…» for a company; the same with the sale's («encargo-venta…»).
     */
    public static function template(string $personType = 'fisica', string $key = self::TEMPLATE_KEY): ?FormTemplate
    {
        $company = $key.'-juridica';

        return FormTemplate::query()->where('status', 'activo')
            ->when($personType === 'juridica', fn ($q) => $q->where('key', 'like', $company.'%'),
                fn ($q) => $q->where('key', 'like', $key.'%')->where('key', 'not like', $company.'%'))
            ->orderByDesc('version')->orderByDesc('id')->first();   // same version: the newest
    }

    /** Panel notice to whoever sent the link and to the team's owner, with the owner file and «Preparar documento». */
    private static function notifyTeam(OwnerIntake $intake, string $title, string $body, ?string $propertyUrl = null): void
    {
        $changed = (array) $intake->changed_fields;
        $body = implode(' ', array_filter([
            in_array('propietario.alta', $changed, true) ? __('propietarios.formulario.aviso_registro') : null,
            $body,
            in_array('inmueble.alta', $changed, true) ? __('propietarios.formulario.aviso_borrador') : null,
        ]));
        $team = Team::query()->find($intake->team_id);
        $responsible = Responsible::forParty($intake->party()->first(), $intake->team_id);   // the client's responsible, else Susel
        $users = User::query()->whereIn('id', array_filter([$intake->sent_by, $team?->getAttribute('user_id'), $responsible?->getKey()]))->get();
        $file = rescue(fn () => OwnerResource::getUrl('view', ['record' => $intake->party_id], panel: 'admin', tenant: $team), null, false);
        $prepare = rescue(fn () => SendForSignature::getUrl(['propietario' => $intake->party_id, 'inmueble' => $intake->property_id], panel: 'admin', tenant: $team), null, false);
        foreach ($users as $user) {
            rescue(fn () => Notification::make()->title($title)->body($body)->icon('heroicon-o-clipboard-document-check')->{$intake->outcome === 'firma_enviada' ? 'success' : 'warning'}()
                ->actions(array_values(array_filter([
                    $file ? Action::make('ficha')->label(__('propietarios.formulario.abrir_ficha'))->url($file) : null,
                    $propertyUrl ? Action::make('inmueble')->label(__('propietarios.formulario.venta.abrir_inmueble'))->url($propertyUrl) : null,
                    $prepare && $intake->outcome !== 'firma_enviada' ? Action::make('preparar')->label(__('Prepare document for signature'))->url($prepare) : null,
                ])))->sendToDatabase($user), report: true);
        }
    }
}
