<?php

declare(strict_types=1);

namespace App\Signing;

use App\Albaranes\CollectionNote;
use App\Capture\Funnel;
use App\Capture\Mandates;
use App\Collaborators\Collaborations;
use App\Collaborators\Collaborator;
use App\Communications\Communications;
use App\Filament\Resources\CollectionNoteResource;
use App\Models\Communication;
use App\Models\PropertyTerms;
use App\Owners\OwnerIntakes;
use App\Owners\OwnerProfile;
use App\Owners\RgpdConsentDocument;
use App\Owners\SpanishIds;
use App\Support\Places;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;
use Throwable;

/**
 * The signing flow: prefill a «Formulario» from the owner/property/mandate data, show what is missing, render the
 * preview, send to one or several signers, reconcile the state with the provider (webhooks are only notices), store
 * the signed PDF and the audit log privately, and send the link or manual reminders by SMS.
 */
final class Signing
{
    /** What a document may read of a collaborator (colaborador.*): never its internal note or its panel access. */
    private const COLLABORATOR_DATA = ['kind', 'name', 'legal_name', 'tax_id', 'email', 'whatsapp', 'contacts', 'address', 'mercantile_registry',
        'agent_registry', 'representative_name', 'representative_tax_id', 'representative_capacity'];

    public function __construct(private SignatureProvider $provider, private SmsGateway $sms) {}

    public static function make(): self
    {
        return app(self::class);
    }

    // ── Data map ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Owner (propietario.*), property (inmueble.*), mandate (encargo.*), collaborator (colaborador.*), CLARTO's fixed
     * data (clarto.*, config/clarto.php) and today (hoy) as one array the template fields read with dot paths. The
     * owner falls back to the mandate's party.
     *
     * @return array<string, mixed>
     */
    public static function context(?Party $party, ?Property $property, ?Instruction $instruction, ?Collaborator $collaborator = null, string $locale = 'es'): array
    {
        $instruction ??= $property ? Instruction::query()->where('property_id', $property->getKey())->latest('id')->first() : null;
        $party ??= $instruction?->party_id ? Party::query()->find($instruction->party_id) : null;
        $property ??= $instruction?->property_id ? Property::query()->find($instruction->property_id) : null;

        $inmueble = $property ? $property->attributesToArray() + [
            'referencia' => $property->reference(),
            'municipio' => Places::cityName($property->city),
            'operacion' => in_array($property->deal_type?->value ?? $property->deal_type, ['rent', 'daily'], true) ? 'alquiler' : 'venta',
        ] : [];

        // The property's mandate data (cadastral reference, rent: fixed or negotiable, sale terms) and its full address line.
        if ($property !== null) {
            $terms = $property->clartoTerms;
            $municipio = (string) Places::cityName($property->city);
            $address = (string) $property->address;
            $inmueble += ['referencia_catastral' => $terms?->cadastral_reference, 'gastos_incluidos' => $terms?->expenses_included, 'domicilio' => implode(', ', array_filter([
                $address,
                trim(implode(' ', array_filter([
                    str_contains($address, (string) $property->postal_code) ? null : $property->postal_code,
                    $municipio !== '' && ! str_contains(mb_strtolower($address), mb_strtolower($municipio)) ? $municipio : null,
                ]))),
            ]))] + ($terms?->rentTerms() ?? []) + ($terms?->saleTerms() ?? []);
        }

        // Owner 360 profile (Propietarios: NIF, fiscal address, representative…) when that feature is installed; never the IBAN.
        $owner = $party && class_exists(OwnerProfile::class)
            ? OwnerProfile::query()->where('party_id', $party->getKey())->first()
            : null;
        $profile = $owner?->makeHidden(['iban', 'co_owners'])->attributesToArray();
        // «domicilio»: the full line as the owner file shows it (postal address when it differs from the fiscal one).
        $address = $owner ? ['domicilio' => $owner->noticeAddressLine(), 'domicilio_fiscal' => $owner->addressLine('fiscal'),
            'domicilio_postal' => ($owner->postal_same_as_fiscal ?? true) ? $owner->addressLine('fiscal') : $owner->addressLine('postal')] : [];

        // A company signs through its representative(s), each with their own e-mail and mobile (the company's as fallback).
        $signer = fn (string $p): ?array => filled($owner?->{$p.'_name'})
            ? ['name' => $owner->{$p.'_name'}, 'email' => $owner->{$p.'_email'} ?: $party?->email, 'phone' => $owner->{$p.'_phone'} ?: $party?->phone] : null;
        // A person's co-owners sign with them, each in their own role: «propietario_2», «propietario_3»…
        $signers = $owner?->person_type === 'juridica'
            ? array_filter(['owner' => $signer('representative'), 'owner_2' => $owner->board_type === 'mancomunados' ? $signer('representative2') : null])
            : array_map(fn (array $one): array => Arr::only($one, ['name', 'email', 'phone']), $owner?->coOwners() ?? []);

        return [
            'propietario' => ($party?->attributesToArray() ?? []) + $address + ($profile ? ['perfil' => array_diff_key($profile, ['iban' => 1])] : []) + ['firmantes' => $signers],
            'inmueble' => $inmueble,
            'encargo' => $instruction?->attributesToArray() ?? [],
            'colaborador' => $collaborator?->only(self::COLLABORATOR_DATA) ?? [],
            'clarto' => (array) config('clarto.empresa'),
            'hoy' => now('Europe/Madrid')->format('d/m/Y'),
            'contrato' => self::contractKeys($party, $owner, $property, $inmueble, $locale),
            '_models' => ['party' => $party, 'property' => $property, 'instruction' => $instruction, 'collaborator' => $collaborator],
        ];
    }

    /**
     * The owner contract's placeholders ({{propietario_nombre}}, {{inmueble_tipo}}, {{renta_mensual}}…) as one flat
     * group: a template field with that key and no source reads it (prefill). Never the IBAN. List values (property
     * type, country, legal form, document type, the representative's title) in $locale: «es» for the contract, «en» or
     * «tr» for its courtesy translation; the rest as entered.
     *
     * @param  array<string, mixed>  $inmueble
     * @return array<string, ?string>
     */
    private static function contractKeys(?Party $party, ?OwnerProfile $owner, ?Property $property, array $inmueble, string $locale = 'es'): array
    {
        $documents = ['nif' => 'NIF', 'nie' => 'NIE', 'cif' => 'CIF', 'passport' => mb_strtolower(trans('propietarios.formulario.documentos.passport', [], $locale)),
            'other' => $locale === 'es' ? 'documento' : 'ID'];
        $country = fn (?string $code): ?string => blank($code) ? null : (\Locale::getDisplayRegion('-'.strtoupper($code), $locale) ?: strtoupper($code));
        $company = $owner?->person_type === 'juridica';
        $personName = trim(implode(' ', array_filter([$owner?->first_name, $owner?->last_name, $owner?->second_last_name])));
        $fullName = ($company ? $owner?->legal_name : $personName) ?: $party?->name;
        $document = $documents[$owner?->tax_id_type ?? ''] ?? null;
        $repDocument = filled($owner?->representative_tax_id) ? ($documents[SpanishIds::taxIdType($owner->representative_tax_id)] ?? 'documento') : null;
        $signer = $company ? (filled($owner?->representative_name) ? $owner->representative_name.' en representación de '.$owner->legal_name : null) : $fullName;
        $signerDocument = $company ? ($repDocument ? $repDocument.' '.$owner->representative_tax_id : null) : ($document && filled($owner?->tax_id) ? $document.' '.$owner->tax_id : null);
        $repType = fn (string $p): ?string => $documents[$owner?->{$p.'_tax_id_type'} ?: (filled($owner?->{$p.'_tax_id'}) ? SpanishIds::taxIdType($owner->{$p.'_tax_id'}) : null)] ?? null;
        $date = fn ($d): ?string => $d instanceof \DateTimeInterface ? $d->format('d/m/Y') : null;
        $registry = $company && filled($owner?->registry_name) ? implode(', ', array_filter([$owner->registry_name,
            filled($owner->registry_volume) ? 'tomo '.$owner->registry_volume : null, filled($owner->registry_folio) ? 'folio '.$owner->registry_folio : null,
            filled($owner->registry_sheet) ? 'hoja '.$owner->registry_sheet : null,
            filled($owner->registry_entry) ? 'inscripción '.$owner->registry_entry.(ctype_digit((string) $owner->registry_entry) ? '.ª' : '') : null])) : null;
        $title = match ($company ? $owner?->representative_capacity : null) {
            'administrador' => trans('propietarios.representative_title_director', [], $locale),
            'apoderado' => trans('propietarios.representative_title_power', ['date' => $date($owner->representative_appointed_at) ?? '—',
                'notary' => $owner->representative_notary ?? '—', 'protocol' => $owner->representative_power_protocol ?? '—'], $locale),
            default => null,
        };
        $joint = $company && $owner?->board_type === 'mancomunados' && filled($owner->representative2_name);
        $type = $property?->property_type instanceof \BackedEnum ? $property->property_type->value : $property?->property_type;
        $empresa = array_filter((array) config('clarto.empresa'), 'is_scalar');
        $others = $owner?->coOwners() ?? [];
        // How each one holds the home is only said when there is something to say: a sole owner is just the owner.
        $told = $owner !== null && ! $company && ($others !== [] || $owner->ownership_pct !== null || ! in_array($owner->holder_type, [null, 'propietario'], true));

        return [
            'propietario_fisica' => $owner && ! $company ? 'Sí' : null,
            'propietario_juridica' => $company ? 'Sí' : null,
            'propietario_nombre' => $owner?->first_name, 'propietario_apellido1' => $owner?->last_name, 'propietario_apellido2' => $owner?->second_last_name,
            'propietario_razon_social' => $owner?->legal_name, 'propietario_representante' => $owner?->representative_name,
            'propietario_representante_documento' => $owner?->representative_tax_id,
            'propietario_tipo_documento' => $document, 'propietario_documento' => $owner?->tax_id,
            'propietario_direccion' => $owner?->fiscal_address, 'propietario_cp' => $owner?->fiscal_postal_code, 'propietario_municipio' => $owner?->fiscal_city,
            'propietario_provincia' => $owner?->fiscal_province, 'propietario_pais' => $country($owner?->fiscal_country),
            'propietario_email' => $party?->email, 'propietario_telefono' => $party?->phone,
            'propietario_nombre_completo' => $fullName, 'propietario_firmante' => $signer, 'propietario_firmante_documento' => $signerDocument,
            // Company («persona jurídica» contract)
            'propietario_forma_juridica' => $company && filled($owner?->legal_form) ? trans('propietarios.legal_forms_contract.'.$owner->legal_form, [], $locale) : null,
            'propietario_domicilio_social' => $company ? (($owner->registered_same_as_fiscal ?? true) ? $owner->addressLine('fiscal') : $owner->addressLine('registered')) : null,
            'propietario_datos_registrales' => $registry,
            'representante_nombre_completo' => $company ? $owner->representative_name : null, 'representante_tipo_documento' => $company ? $repType('representative') : null,
            'representante_documento' => $company ? $owner->representative_tax_id : null, 'representante_cargo' => $company ? $owner->representative_position : null,
            'representante_titulo' => $title,
            'representante2_nombre_completo' => $joint ? $owner->representative2_name : null, 'representante2_tipo_documento' => $joint ? $repType('representative2') : null,
            'representante2_documento' => $joint ? $owner->representative2_tax_id : null, 'representante2_cargo' => $joint ? $owner->representative2_position : null,
            'inmueble_tipo' => $type ? (Lang::has('clarto.property_types.'.$type, $locale, false) ? trans('clarto.property_types.'.$type, [], $locale) : (Property::TYPES[$type] ?? $type)) : null,
            'inmueble_direccion' => $property?->address, 'inmueble_cp' => $property?->postal_code, 'inmueble_municipio' => Places::cityName($property?->city),
            'inmueble_provincia' => SpanishIds::provinceForPostalCode($property?->postal_code) ?? $property?->region?->name,
            'referencia_catastral' => $inmueble['referencia_catastral'] ?? null, 'gastos_incluidos' => $inmueble['gastos_incluidos'] ?? null,
            'renta_fija' => $inmueble['renta_fija'] ?? null, 'renta_negociable' => $inmueble['renta_negociable'] ?? null, 'renta_mensual' => $inmueble['renta_mensual'] ?? null,
            'renta_minima' => $inmueble['renta_minima'] ?? null, 'renta_maxima' => $inmueble['renta_maxima'] ?? null,
            'fecha_firma' => now('Europe/Madrid')->format('d/m/Y'), 'lugar_firma' => $empresa['localidad'] ?? null,
            // Sale mandate («Configuración acuerdo de venta»): exclusive or not, months, renewal, % and price.
            ...array_map(fn (string $k): mixed => $inmueble[$k] ?? null, array_combine(PropertyTerms::SALE_KEYS, PropertyTerms::SALE_KEYS)),
            'propietario_titularidad' => $told ? OwnerProfile::holding($owner->holder_type, $owner->ownership_pct, $locale) : null,
        ] + collect($others)->flatMap(fn (array $one, string $role): array => [$role.'_nombre' => $one['name'], $role.'_documento' => $one['tax_id'],
            $role.'_titularidad' => OwnerProfile::holding($one['type'], $one['share'], $locale)])->all()
        + collect($empresa)->mapWithKeys(fn ($v, string $k): array => ['clarto_'.$k => (string) $v])->all();
    }

    /**
     * Values of the template's fields from the context, and the labels of the required ones still empty.
     *
     * @param  array<string, mixed>  $context
     * @return array{values: array<string, ?string>, missing: list<string>}
     */
    public static function prefill(FormTemplate $template, array $context): array
    {
        $values = [];
        foreach ((array) $template->fields as $field) {
            $value = null;
            // "a|b": first one with a value; no source: the contract key of the same name (contrato.propietario_nombre…)
            $paths = array_filter(explode('|', (string) ($field['source'] ?? ''))) ?: ['contrato.'.$field['key']];
            foreach ($paths as $path) {
                if (filled($value = self::format(data_get($context, trim($path))))) {
                    break;
                }
            }
            $values[$field['key']] = $value;
        }
        // The other owners go in every document that has a place for them, whether or not its field list names them.
        $values += array_filter((array) ($context['contrato'] ?? []), fn (string $key): bool => preg_match('/^propietario_(\d+_|titularidad$)/', $key) === 1, ARRAY_FILTER_USE_KEY);

        return ['values' => $values, 'missing' => self::missing($template, $values)];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return list<string>
     */
    public static function missing(FormTemplate $template, array $values): array
    {
        return array_values(array_map(
            fn (array $f): string => (string) ($f['label'] ?? $f['key']),
            array_filter((array) $template->fields, fn (array $f): bool => ($f['required'] ?? false) && blank($values[$f['key']] ?? null)),
        ));
    }

    /**
     * A field filled from the collaborator's file or from CLARTO's fixed data: never typed in when sending (send()
     * takes it again from the source), so a gap is completed in the file or in config/clarto.php. CLARTO's town
     * (clarto.localidad) is only the default place: it can be typed (where the keys are handed over, where it is signed).
     *
     * @param  array<string, mixed>  $field
     */
    public static function fromFile(array $field): bool
    {
        $source = (string) ($field['source'] ?? '');

        return $source !== 'clarto.localidad' && (bool) preg_match('/^(colaborador|clarto)\./', $source);
    }

    /**
     * Default signers from the template roles: "owner" → the owner, "collaborator" → who signs for the collaborator
     * (with the SMS code when there is a mobile), "staff" → the user sending, except the «CLARTO» role, which is always
     * CLARTO's representative at the company address (config clarto.empresa).
     */
    public static function defaultSigners(?FormTemplate $template, array $context, ?object $user): array
    {
        $party = $context['_models']['party'] ?? null;
        $c = $context['colaborador'] ?? [];
        $roles = $template?->roles ?: [['key' => 'propietario', 'label' => 'Propietario/a', 'from' => 'owner']];

        $ownerSigners = (array) ($context['propietario']['firmantes'] ?? []);

        // An optional role (e.g. the second joint administrator) is left out when its file has no one for it: it is
        // added by hand only when the document carries its signature (checked on sending).
        return array_values(array_filter(array_map(function (array $role) use ($party, $c, $user, $ownerSigners): ?array {
            $signer = $ownerSigners[$role['key']] ?? match ($role['from'] ?? '') {
                'owner' => $ownerSigners['owner'] ?? ['name' => $party?->name, 'email' => $party?->email, 'phone' => $party?->phone],
                'owner_2' => $ownerSigners['owner_2'] ?? ['name' => null, 'email' => null, 'phone' => null],
                'collaborator' => ['name' => ($c['kind'] ?? null) === 'empresa' ? ($c['representative_name'] ?? null) : ($c['name'] ?? null), 'email' => $c['email'] ?? null, 'phone' => $c['whatsapp'] ?? null],
                'staff' => strtoupper((string) ($role['docuseal_role'] ?? $role['key'])) === AutoSign::ROLE
                    ? ['name' => config('clarto.empresa.representante') ?: $user?->name, 'email' => config('clarto.empresa.correo') ?: $user?->email, 'phone' => null]
                    : ['name' => $user?->name, 'email' => $user?->email, 'phone' => null],
                default => ['name' => null, 'email' => null, 'phone' => null],
            };
            if (($role['optional'] ?? false) && blank($signer['name'] ?? null)) {
                return null;
            }

            return ['role' => $role['key'], 'require_phone_2fa' => ($role['from'] ?? '') === 'collaborator' && self::phone($signer['phone']) !== null] + $signer;
        }, $roles)));
    }

    /** A value nobody knows yet, to be written by hand. */
    public const BLANK = '__________';

    /**
     * The document as it will be sent: the uploaded PDF, the template's PDF, or the template text with the values.
     *
     * @param  array<string, ?string>  $values
     * @param  ?array<string, mixed>  $own  what was changed in its text for this one (TemplateEditor::own)
     */
    public static function documentPdf(?FormTemplate $template, array $values, string $title, ?string $attachmentPath = null, ?array $own = null): string
    {
        $disk = Storage::disk(config('firma.disk'));
        if (filled($attachmentPath)) {
            return (string) $disk->get($attachmentPath);
        }
        if ($template?->source === 'pdf' && filled($template->pdf_path)) {
            return (string) $disk->get($template->pdf_path);
        }

        $labels = collect((array) $template?->fields)->pluck('label', 'key');
        if ($template?->source === 'docx' && filled($template->pdf_path)) {   // the owner's Word document, filled in and converted
            return DocxPdf::make(TemplateEditor::tailored($template, $own), $values, $labels->all(),
                collect((array) $template->fields)->mapWithKeys(fn (array $f): array => [$f['key'] => (bool) ($f['required'] ?? false)])->all());
        }
        // {{#key}}…{{/key}}: that text only when the field has a value (optional parts of a clause).
        $text = preg_replace_callback('/\{\{#([a-zA-Z0-9_]+)\}\}(.*?)\{\{\/\1\}\}/s', fn (array $m): string => filled($values[$m[1]] ?? null) ? $m[2] : '', (string) $template?->body);
        $body = filled($template?->body)
            ? preg_replace_callback('/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/', fn (array $m): string => filled($values[$m[1]] ?? null) ? (string) $values[$m[1]] : '['.__('missing').': '.($labels[$m[1]] ?? $m[1]).']', $text)
            : $labels->map(fn ($label, $key) => $label.': '.($values[$key] ?? ''))->implode("\n");

        return SimplePdf::make($title, (string) $body);
    }

    // ── Send ────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array{texto?: ?array<string, mixed>, expires_at?: ?string, replaces_id?: ?int, template_id?: ?int, attachment?: ?string, title: string, party_id?: ?int, property_id?: ?int, instruction_id?: ?int, collaborator_id?: ?int, team_id?: ?int, values?: array<string, mixed>, signature_level?: ?string, signers: list<array{role: string, name: ?string, email?: ?string, phone?: ?string, require_phone_2fa?: bool}>}  $input
     */
    public function send(array $input, ?int $actorId = null): SignatureRequest
    {
        $template = filled($input['template_id'] ?? null) ? FormTemplate::query()->findOrFail($input['template_id']) : null;
        $attachment = $input['attachment'] ?? null;
        if ($template === null && blank($attachment)) {
            throw new SigningFailed(__('Choose a template or attach a PDF.'));
        }
        if ($template !== null && $template->status !== 'activo') {
            throw new SigningFailed(__('Only active templates can be sent for signature.'));
        }
        $ctx = self::context(
            filled($input['party_id'] ?? null) ? Party::query()->find($input['party_id']) : null,
            filled($input['property_id'] ?? null) ? Property::query()->find($input['property_id']) : null,
            filled($input['instruction_id'] ?? null) ? Instruction::query()->find($input['instruction_id']) : null,
            filled($input['collaborator_id'] ?? null) ? Collaborator::query()->find($input['collaborator_id']) : null,
        );
        $models = $ctx['_models'];
        $kind = $template?->collaboratorKind();
        if ($kind !== null && $models['collaborator']?->kind !== $kind) {
            throw new SigningFailed($models['collaborator'] === null
                ? __('This document is for a collaborator: choose one.')
                : __('This version is for another type of collaborator: use the one for :kind.', ['kind' => __('colaboradores.kinds.'.$models['collaborator']->kind)]));
        }
        $values = array_map(fn ($v): ?string => blank($v) ? null : trim((string) $v), (array) ($input['values'] ?? []));
        if ($template !== null) {   // data from the collaborator's file and CLARTO's fixed data: always from the source, never as typed
            $prefilled = self::prefill($template, $ctx)['values'];
            foreach ((array) $template->fields as $field) {
                if (self::fromFile($field) || (($field['source'] ?? null) === 'clarto.localidad' && blank($values[$field['key']] ?? null))) {
                    $values[$field['key']] = $prefilled[$field['key']];   // CLARTO's town: what was typed, else the default
                }
            }
        }
        if ($template !== null && ($missing = self::missing($template, $values)) !== []) {
            throw new SigningFailed(__('Missing data: :fields', ['fields' => implode(', ', $missing)]));
        }
        $level = $template?->signature_level ?? ($input['signature_level'] ?? 'simple');
        if (! $this->provider->supportsLevel($level)) {
            throw new SigningFailed(__('The signature provider cannot deliver an advanced signature in this environment (only DocuSeal EU, production).'));
        }
        $signers = $this->signers($input['signers'] ?? [], $template);
        // An owner's mandate goes with all its owners or not at all.
        if ($template !== null && OwnerIntakes::isMandate((string) $template->key)) {
            $owners = array_filter((array) $ctx['propietario']['firmantes'], fn (string $role): bool => str_starts_with($role, 'propietario_'), ARRAY_FILTER_USE_KEY);
            if (array_diff_key($owners, collect((array) $template->roles)->keyBy('key')->all()) !== []) {
                throw new SigningFailed(__('captacion.encargo.sin_sitio_titulares'));
            }
            if (($unsigned = array_diff_key($owners, array_column($signers, null, 'role'))) !== []) {
                throw new SigningFailed(__('propietarios.titulares.falta_firmante', ['nombres' => implode(', ', array_column($unsigned, 'name'))]));
            }
        }
        // Checked on the document as it will be sent: an optional part ({{#key}}…{{/key}}) may carry a signature,
        // e.g. the second joint administrator's, which is only there when that field has a value.
        $labels = collect((array) $template?->fields)->pluck('label', 'key')->all();
        $own = $template?->source === 'docx' ? ($input['texto'] ?? null) : null;
        if ($template?->source === 'panel') {
            self::ensureSignatureTags((string) preg_replace_callback('/\{\{#([a-zA-Z0-9_]+)\}\}(.*?)\{\{\/\1\}\}/s',
                fn (array $m): string => filled($values[$m[1]] ?? null) ? $m[2] : '', (string) $template->body), $signers);
        } elseif ($template?->source === 'docx') {
            self::ensureSignatureTags(DocxPdf::text(DocxPdf::fill(TemplateEditor::tailored($template, $own), $values, $labels, [])), $signers);
        }
        if ($this->provider->name() === 'docuseal' && $this->provider->environment() === 'sandbox') {
            self::ensureFictitious($signers);
        }

        $title = trim((string) $input['title']) ?: ($template?->name ?? __('Document'));
        $pdf = self::documentPdf($template, $values, $title, $attachment, $own);
        if (! str_starts_with($pdf, '%PDF')) {
            throw new SigningFailed(__('The document is not a PDF.'));
        }
        $path = 'firma/enviados/'.Str::uuid().'.pdf';
        Storage::disk(config('firma.disk'))->put($path, $pdf);

        $request = SignatureRequest::query()->create([
            'team_id' => $models['property']?->team_id ?? $models['party']?->team_id ?? $models['instruction']?->team_id ?? $models['collaborator']?->team_id ?? $input['team_id'] ?? null,
            'form_template_id' => $template?->getKey(),
            'template_key' => $template?->key,
            'template_version' => $template?->version,
            'template_snapshot' => $template === null ? null : $template->snapshot() + array_filter(['texto' => $own]),
            'title' => $title,
            'party_id' => $models['party']?->getKey(),
            'property_id' => $models['property']?->getKey(),
            'instruction_id' => $models['instruction']?->getKey(),
            'collaborator_id' => $models['collaborator']?->getKey(),
            'values' => $values,
            'document_path' => $path,
            'document_sha256' => hash('sha256', $pdf),
            'signature_level' => $level,
            'driver' => $this->provider->name(),
            'environment' => $this->provider->environment(),
            'status' => 'borrador',
            'created_by' => $actorId,
            'expires_at' => filled($input['expires_at'] ?? null) ? Carbon::parse($input['expires_at'], 'Europe/Madrid')->endOfDay()->timezone(config('app.timezone')) : null,
            'replaces_id' => $input['replaces_id'] ?? null,
        ]);
        foreach ($signers as $i => $s) {
            $request->signers()->create($s + ['position' => $i, 'external_id' => 'clarto-'.Str::uuid()]);
        }
        if ($template !== null && $template->used_at === null) {
            $template->forceFill(['used_at' => now()])->save();   // from now on this version is immutable
        }

        // A provider template is filled by the provider; an uploaded/attached PDF or one generated here is sent as is.
        $sendPdf = ($template === null || $template->source !== 'docuseal') ? $pdf : null;
        try {
            $created = $this->provider->create($request->load('template'), $sendPdf);
        } catch (Throwable $e) {
            $request->forceFill(['status' => 'error', 'last_error' => $e instanceof SigningFailed ? $e->getMessage() : __('The signature provider failed.')])->save();
            report($e);

            throw $e instanceof SigningFailed ? $e : new SigningFailed(__('The signature provider failed.'), 0, $e);
        }

        $byExternal = collect($created['submitters'])->keyBy('external_id');
        foreach ($request->signers as $signer) {
            $c = $byExternal[$signer->external_id] ?? null;
            $signer->forceFill(['provider_submitter_id' => $c['id'] ?? null, 'sign_url' => $c['url'] ?? null, 'status' => 'enviado', 'sent_at' => now()])->save();
        }
        $request->forceFill(['provider_submission_id' => $created['submission_id'], 'status' => 'enviada', 'sent_at' => now(), 'last_error' => null])->save();

        return $request->refresh();
    }

    // ── Cancel ──────────────────────────────────────────────────────────────────────────────────────────────────

    /** Cancels an open request at the provider (its links stop working) and marks it «anulada». */
    public function cancel(SignatureRequest $request): SignatureRequest
    {
        // The same turn as reconcile(): what somebody has just finished signing is not cancelled.
        return Cache::lock('firma-solicitud:'.$request->getKey(), 120)->block(30, function () use ($request): SignatureRequest {
            if ($request->refresh()->isFinal()) {
                throw new SigningFailed(__('This request is already finished: it cannot be cancelled.'));
            }
            if (filled($request->provider_submission_id)) {
                $this->providerFor($request)->cancel($request->provider_submission_id);
            }
            $request->forceFill(['status' => 'anulada', 'last_error' => null])->save();

            return $request;
        });
    }

    // ── From the panel, without entering DocuSeal ─────────────────────────────────────────────────────────────────

    /**
     * Corrects a signer's e-mail and/or mobile and sends them the request again (e-mail, and SMS with a new mobile).
     * With nothing to correct it is the manual reminder: the signing e-mail again.
     */
    public function correctSigner(SignatureSigner $signer, ?string $email = null, ?string $phone = null): SignatureSigner
    {
        $request = $signer->request;
        $provider = $this->docusealOf($request);
        if (in_array($signer->status, ['firmado', 'rechazado'], true) || blank($signer->provider_submitter_id) || AutoSign::isFor($signer)) {
            throw new SigningFailed(__('This signer has nothing left to sign.'));
        }
        $email = filled($email) ? mb_strtolower(trim($email)) : null;
        if ($email !== null && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new SigningFailed(__('The e-mail is not valid.'));
        }
        $phone = filled($phone) ? (self::phone($phone) ?? throw new SigningFailed(__('The signer has no valid mobile number.'))) : null;
        $changes = array_filter(['email' => $email !== $signer->email ? $email : null, 'phone' => $phone !== $signer->phone ? $phone : null]);
        $provider->updateSigner((string) $signer->provider_submitter_id, $changes);
        $signer->forceFill($changes)->save();

        return $signer;
    }

    /** Sets, extends or removes (null) the date after which nobody can sign; DocuSeal then marks it expired. */
    public function setExpiry(SignatureRequest $request, ?Carbon $at): SignatureRequest
    {
        if ($request->isFinal()) {
            throw new SigningFailed(__('This request is already finished.'));
        }
        $at = $at?->copy()->endOfDay();
        if ($at !== null && $at->isPast()) {
            throw new SigningFailed(__('The date must be in the future.'));
        }
        if ($request->driver === 'docuseal' && filled($request->provider_submission_id)) {
            $this->docusealOf($request)->setExpiry($request->provider_submission_id, $at);
        }
        $request->forceFill(['expires_at' => $at])->save();

        return $request;
    }

    /**
     * CLARTO signs now from the panel (with the uploaded signature image or the representative's name), whether or not
     * the automatic signature is on. Only when everyone else has signed: DocuSeal keeps the order.
     */
    public function signAsClarto(SignatureRequest $request): SignatureRequest
    {
        $provider = $this->docusealOf($request);
        $signers = $request->signers()->get();
        $clarto = $signers->first(fn (SignatureSigner $s): bool => strtoupper((string) ($s->provider_role ?: $s->role)) === AutoSign::ROLE
            && ! in_array($s->status, ['firmado', 'rechazado'], true) && filled($s->provider_submitter_id));
        if ($clarto === null) {
            throw new SigningFailed(__('There is no CLARTO signature pending in this request.'));
        }
        if ($signers->contains(fn (SignatureSigner $s): bool => ! $s->is($clarto) && $s->status !== 'firmado')) {
            throw new SigningFailed(__('CLARTO signs last: the others have not all signed yet.'));
        }
        $provider->autoSign((string) $clarto->provider_submitter_id, AutoSign::fields());

        return $this->reconcile($request);
    }

    /** The DocuSeal provider of a request that is open there (in the environment it was sent in). */
    private function docusealOf(SignatureRequest $request): DocusealProvider
    {
        if ($request->isFinal() || blank($request->provider_submission_id)) {
            throw new SigningFailed(__('This request is not open in DocuSeal.'));
        }
        $provider = $this->providerFor($request);
        if (! $provider instanceof DocusealProvider) {
            throw new SigningFailed(__('This request is not open in DocuSeal.'));
        }

        return $provider;
    }

    /**
     * Safety net for what the webhook does not bring (a notice lost while the panel was down, an expiry): brings every
     * open request of the current provider and environment to DocuSeal's state, which also fires CLARTO's automatic
     * signature. Run by the scheduler (clarto:firma-conciliar). Returns how many were checked and how many failed.
     *
     * @return array{checked: int, failed: int}
     */
    public function reconcileOpen(): array
    {
        $checked = $failed = 0;
        SignatureRequest::query()->open()->where('driver', 'docuseal')->where('driver', $this->provider->name())
            ->where('environment', (string) $this->provider->environment())->whereNotNull('provider_submission_id')->orderBy('id')->each(function (SignatureRequest $request) use (&$checked, &$failed): void {
                try {
                    $this->reconcile($request);
                    $checked++;
                } catch (Throwable $e) {
                    report($e);
                    $failed++;
                }
            });

        return ['checked' => $checked, 'failed' => $failed];
    }

    // ── Reconciliation and webhooks ─────────────────────────────────────────────────────────────────────────────

    /** Brings the request to the provider's authoritative state; on completion stores the signed PDF and the audit log. */
    public function reconcile(SignatureRequest $request): SignatureRequest
    {
        if (blank($request->provider_submission_id)) {
            return $request;
        }
        $provider = $this->providerFor($request);

        return Cache::lock('firma-solicitud:'.$request->getKey(), 120)->block(30, function () use ($request, $provider): SignatureRequest {
            $request->refresh();
            $before = ['status' => $request->status, 'last_error' => $request->last_error, 'signers' => $request->signers()->pluck('status', 'id')->all()];
            $state = $provider->fetch($request->provider_submission_id);
            $this->applySigners($request, $state);
            // Everyone else has signed: CLARTO signs by itself (AutoSign), then the state is read again.
            if ($provider instanceof DocusealProvider && ! $request->isFinal() && ($clarto = AutoSign::due($request)) !== null) {
                try {
                    $provider->autoSign((string) $clarto->provider_submitter_id, AutoSign::fields());
                    $state = $provider->fetch($request->provider_submission_id);
                    $this->applySigners($request, $state);
                } catch (SigningFailed $e) {   // never blocks the webhook: CLARTO can still sign from its link
                    report($e);
                    $request->forceFill(['last_error' => mb_substr(__('CLARTO\'s automatic signature failed: :e', ['e' => $e->getMessage()]), 0, 250)])->save();
                }
            }

            $rank = ['borrador' => 0, 'error' => 0, 'enviada' => 1, 'en_curso' => 2];
            if (! $request->isFinal() && ($rank[$state['status']] ?? 3) >= ($rank[$request->status] ?? 0)) {
                $request->status = $state['status'];
            }
            $justCompleted = $request->status === 'completada' && $request->completed_at === null;
            if ($justCompleted) {
                $request->completed_at = $state['completed_at'] ?? now();
            }
            $request->forceFill(['reconciled_at' => now()])->save();

            if ($request->status === 'completada') {
                $this->storeDocuments($request, $provider);
            }
            if ($justCompleted) {
                self::afterSigned($request, $state, 'firma');
            }
            SignatureNotice::changes($request->refresh(), $before);
            rescue(fn () => Mandates::changed($request), report: true);

            return $request;
        });
    }

    /**
     * Signed on paper: the scan of the signed document (PDF, JPG or PNG, type read from its bytes) is filed with the
     * request, which becomes «completada» with that date; a link still open at the provider is cancelled first so it
     * cannot be signed twice. Then the same as a signature online (collaborator's welcome, owner's RGPD consent).
     *
     * @param  string  $path  the scan, already on the signing disk
     * @param  array<string, string>  $ownerValues  what the owner ticked on paper (e.g. the RGPD document's Sí/No)
     */
    public function signedOnPaper(SignatureRequest $request, string $path, ?string $originalName, Carbon $signedAt, array $ownerValues = []): SignatureRequest
    {
        $signedAt = $signedAt->copy()->timezone(config('app.timezone'));   // stored as the app's time, like every other date
        $disk = Storage::disk(config('firma.disk'));
        $bytes = (string) $disk->get($path);
        if (! in_array((new \finfo(FILEINFO_MIME_TYPE))->buffer($bytes), ['application/pdf', 'image/jpeg', 'image/png'], true)) {
            $disk->delete($path);

            throw new SigningFailed(__('The scan must be a PDF, JPG or PNG.'));
        }
        if (in_array($request->status, ['completada', 'anulada'], true)) {
            $disk->delete($path);

            throw new SigningFailed(__('This request is already finished: it cannot be signed on paper.'));
        }
        if (filled($request->provider_submission_id) && ! $request->isFinal()) {
            try {
                $this->providerFor($request)->cancel($request->provider_submission_id);
            } catch (Throwable $e) {   // never blocks the paper signature: the team is told on the request
                report($e);
                $request->forceFill(['last_error' => mb_substr(__('Signed on paper, but the online link could not be cancelled: :e', ['e' => $e->getMessage()]), 0, 250)])->save();
            }
        }
        $before = ['status' => $request->status, 'last_error' => $request->last_error, 'signers' => $request->signers()->pluck('status', 'id')->all()];
        DB::transaction(function () use ($request, $path, $originalName, $bytes, $signedAt): void {
            $request->documents()->create(['kind' => 'papel', 'name' => mb_substr($originalName ?: basename($path), 0, 200), 'path' => $path,
                'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes)]);
            $request->signers()->where('status', '!=', 'firmado')->update(['status' => 'firmado', 'signed_at' => $signedAt]);
            $request->forceFill(['status' => 'completada', 'completed_at' => $signedAt])->save();
        });
        $owner = $request->signers()->whereIn('role', collect((array) $request->template?->roles)->where('from', 'owner')->pluck('key'))->first();
        self::afterSigned($request, ['submitters' => [['external_id' => $owner?->external_id, 'values' => $ownerValues]]], 'papel');
        SignatureNotice::changes($request->refresh(), $before);

        return $request;
    }

    /**
     * What follows a request signed by everyone, online or on paper: a collaborator's welcome; an owner's RGPD consent
     * into their file. Never blocks the signature.
     *
     * @param  array{submitters?: list<array<string, mixed>>}  $state
     */
    private static function afterSigned(SignatureRequest $request, array $state, string $how): void
    {
        self::welcomeCollaborator($request);
        try {
            RgpdConsentDocument::signed($request, $state, $how);
        } catch (Throwable $e) {
            report($e);
        }
        try {
            OwnerIntakes::mandateSigned($request);   // a signed owner mandate: WhatsApp to the client's responsible
        } catch (Throwable $e) {
            report($e);
        }
        try {
            Funnel::mandateSigned($request);   // a home won by «Captación automatizada»
        } catch (Throwable $e) {
            report($e);
        }
        try {
            // A signed owner mandate: its expected charge («Prefactura → Notas»), once per document.
            $note = CollectionNote::fromSignature($request);
            if ($note?->wasRecentlyCreated && $note->base_amount === null) {
                CollectionNoteResource::notifyMissingAmount($note);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Each signer to the provider's state; a state never goes back.
     *
     * @param  array{submitters: list<array<string, mixed>>}  $state
     */
    private function applySigners(SignatureRequest $request, array $state): void
    {
        $signers = $request->signers()->get()->keyBy('external_id');
        foreach ($state['submitters'] as $s) {
            $signer = $signers[$s['external_id'] ?? ''] ?? $request->signers()->where('provider_submitter_id', $s['id'])->first();
            if ($signer === null) {
                continue;
            }
            $changes = ['provider_submitter_id' => $signer->provider_submitter_id ?? $s['id']];
            if ((SignatureSigner::RANK[$s['status']] ?? 0) > (SignatureSigner::RANK[$signer->status] ?? 0)) {
                $changes['status'] = $s['status'];
            }
            if ($signer->decline_reason === null && filled($s['decline_reason'] ?? null)) {
                $changes['decline_reason'] = mb_substr((string) $s['decline_reason'], 0, 1000);
            }
            foreach (['viewed_at', 'signed_at', 'declined_at'] as $col) {
                if ($signer->{$col} === null && filled($s[$col] ?? null)) {
                    $changes[$col] = $s[$col];
                }
            }
            // Recorded only when the provider itself confirms the code (an SMS of ours never counts).
            if ($signer->otp_verified_at === null && filled($s['otp_verified_at'] ?? null)) {
                $changes += ['otp_verified_at' => $s['otp_verified_at'], 'otp_channel' => 'sms'];
            }
            $signer->forceFill($changes)->save();
        }
    }

    /**
     * DocuSeal webhook: signature check, one row per event (a repeated delivery does nothing), then reconciliation
     * with an authenticated GET. Answers the HTTP status to return (DocuSeal retries on 5xx).
     *
     * @return array{0: int, 1: string}
     */
    public static function handleDocusealWebhook(string $raw, ?string $signature): array
    {
        $provider = new DocusealProvider();
        if (! $provider->verifyWebhook($raw, $signature)) {
            return [401, 'no_autorizado'];
        }
        $event = json_decode($raw, true);
        $type = (string) ($event['event_type'] ?? '');
        if (! is_array($event) || $type === '' || str_starts_with($type, 'template.')) {
            return [200, 'ignorado'];
        }
        $data = (array) ($event['data'] ?? []);
        $submission = (string) (str_starts_with($type, 'form.') ? ($data['submission_id'] ?? $data['submission']['id'] ?? '') : ($data['id'] ?? ''));
        $key = hash('sha256', implode('|', [$type, $event['timestamp'] ?? '', $data['id'] ?? '', $submission]));

        $request = $submission === '' ? null : SignatureRequest::query()
            ->where('driver', 'docuseal')->where('environment', $provider->environment())->where('provider_submission_id', $submission)->first();

        try {
            $row = DB::transaction(fn () => SignatureEvent::query()->create([
                'provider' => 'docuseal', 'event_key' => $key, 'event_type' => mb_substr($type, 0, 60),
                'signature_request_id' => $request?->getKey(), 'payload' => self::redactEvent($event, $request !== null), 'result' => $request ? 'recibido' : 'huerfano',
            ]));
        } catch (UniqueConstraintViolationException) {
            return [200, 'duplicado'];
        }
        if ($request === null) {
            return [200, 'huerfano'];
        }

        try {
            (new self($provider, app(SmsGateway::class)))->reconcile($request);
            $row->forceFill(['result' => 'procesado'])->save();
        } catch (Throwable $e) {
            report($e);
            $row->delete();   // let DocuSeal's retry process it again

            return [503, 'reintentar'];
        }

        return [200, 'procesado'];
    }

    /**
     * What is kept of a DocuSeal event: never e-mails, IPs, browsers, values or document links (the state comes from
     * the reconciliation anyway). The DocuSeal account is shared with other companies of the group, whose events
     * also arrive here: of those (orphans) only the type and ids are kept.
     *
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private static function redactEvent(array $event, bool $ours): array
    {
        $data = (array) ($event['data'] ?? []);
        $keep = $ours ? ['id', 'submission_id', 'status', 'role', 'external_id', 'sent_at', 'opened_at', 'completed_at', 'declined_at'] : ['id', 'submission_id'];
        $kept = array_intersect_key($data, array_flip($keep));
        if (! isset($kept['submission_id']) && isset($data['submission']['id'])) {
            $kept['submission_id'] = $data['submission']['id'];
        }

        return ['event_type' => $event['event_type'] ?? null, 'timestamp' => $event['timestamp'] ?? null, 'data' => array_filter($kept, fn ($v) => is_scalar($v) || $v === null)];
    }

    /**
     * The collaboration agreement is signed by everyone: a pending collaborator becomes active and, if never invited,
     * gets the invitation to the collaborator panel (decided by the owner, 30/11/2026). Never blocks the reconciliation.
     */
    private static function welcomeCollaborator(SignatureRequest $request): void
    {
        $collaborator = $request->collaborator_id ? Collaborator::query()->find($request->collaborator_id) : null;
        if ($collaborator === null || $request->template?->collaboratorKind() === null) {
            return;
        }
        try {
            if ($collaborator->status === Collaborator::PENDING) {
                $collaborator->forceFill(['status' => Collaborator::ACTIVE])->save();
                Collaborator::log($collaborator, 'activado', ['por' => 'firma', 'solicitud' => $request->getKey()]);
            }
            if ($collaborator->status === Collaborator::ACTIVE && $collaborator->invited_at === null) {
                $result = Collaborations::invite($collaborator);
                if (! $result['ok']) {
                    $request->forceFill(['last_error' => mb_substr(__('Signed, but the invitation was not sent: :e', ['e' => $result['message']]), 0, 250)])->save();
                }
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /** Idempotent: a document already stored (same request, kind and name) is never downloaded or stored again. */
    private function storeDocuments(SignatureRequest $request, SignatureProvider $provider): void
    {
        foreach ($provider->documents($request->provider_submission_id) as $doc) {
            $name = mb_substr($doc['name'], 0, 200);
            if ($request->documents()->where('kind', $doc['kind'])->where('name', $name)->exists()) {
                continue;
            }
            $bytes = $provider->download($doc['url']);
            $path = 'firma/firmados/'.$request->getKey().'/'.$doc['kind'].'-'.Str::slug($name).'-'.Str::random(6).'.pdf';
            Storage::disk(config('firma.disk'))->put($path, $bytes);
            try {
                DB::transaction(fn () => $request->documents()->create(['kind' => $doc['kind'], 'name' => $name, 'path' => $path, 'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes)]));
            } catch (UniqueConstraintViolationException) {
                Storage::disk(config('firma.disk'))->delete($path);
            }
        }
    }

    private function providerFor(SignatureRequest $request): SignatureProvider
    {
        $provider = $request->driver === 'docuseal' ? new DocusealProvider() : new SimulatedSignatureProvider();
        if ($provider->environment() !== $request->environment) {
            throw new SigningFailed(__('This request was sent in another DocuSeal environment (:env).', ['env' => $request->environment]));
        }

        return $provider;
    }

    // ── SMS ─────────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * Signing link (kind "enlace") or manual reminder ("recordatorio") by SMS to one signer. Only to the test
     * destinations while FIRMA_SMS_ONLY_TEST_DESTINATIONS is on. Never changes the signature level.
     */
    public function sendSms(SignatureSigner $signer, string $kind, ?int $actorId = null): SmsMessage
    {
        $request = $signer->request;
        $to = self::phone($signer->phone);
        if ($to === null) {
            throw new SigningFailed(__('The signer has no valid mobile number.'));
        }
        if ($request->isFinal() || in_array($signer->status, ['firmado', 'rechazado'], true)) {
            throw new SigningFailed(__('There is nothing left to sign for this signer.'));
        }
        if (blank($signer->sign_url)) {
            throw new SigningFailed(__('The provider has not given a signing link for this signer (simulation or not sent).'));
        }

        $title = Str::ascii($request->title);
        $prefix = $kind === 'recordatorio' ? 'CLARTO: recordatorio, sigue pendiente su firma de "' : 'CLARTO: tiene un documento para firmar "';
        $suffix = '": ';
        $room = 160 - strlen($prefix) - strlen($suffix) - strlen($signer->sign_url);
        $text = $prefix.mb_strimwidth($title, 0, max(10, $room), '…').$suffix.$signer->sign_url;
        $logged = str_replace($signer->sign_url, '[enlace de firma]', $text);

        $blocked = config('firma.sms.only_test_destinations') && ! in_array($to, (array) config('firma.sms.test_destinations'), true);
        $result = $blocked
            ? ['status' => 'bloqueado', 'id' => null, 'error' => __('Not a test destination: real SMS to customers are not enabled yet.')]
            : $this->sms->send($to, $text, 'firma-'.$request->getKey().'-'.$signer->getKey());

        $sms = SmsMessage::query()->create([
            'signature_request_id' => $request->getKey(), 'signature_signer_id' => $signer->getKey(), 'kind' => $kind,
            'to' => $to, 'text' => $logged, 'driver' => $this->sms->name(), 'status' => $result['status'],
            'provider_message_id' => $result['id'], 'error' => $result['error'] ? mb_substr($result['error'], 0, 250) : null, 'sent_by' => $actorId,
        ]);
        // Client timeline (Comunicaciones): the signer's contact, link masked.
        Communications::record($request->team_id, 'sms', Communication::OUT, [
            'phone' => '+'.$to, 'body' => $logged, 'status' => $result['status'] === 'aceptado' ? 'enviado' : 'error', 'error' => $sms->error,
            'provider_id' => $result['id'], 'purpose' => 'firma', 'source' => 'firma', 'user_id' => $actorId, 'related' => $request,
        ]);
        if (in_array($result['status'], ['rechazado', 'error'], true)) {
            SignatureNotice::problem($request, __('The SMS to :name was not sent: :e', ['name' => $signer->name, 'e' => (string) $sms->error]));
        }

        return $sms;
    }

    /** Spanish mobile/landline without prefix → 34…; otherwise digits only (international, no "+"). */
    public static function phone(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);
        if (str_starts_with((string) $phone, '00')) {
            $digits = substr($digits, 2);
        }
        if (preg_match('/^[6789]\d{8}$/', $digits)) {
            $digits = '34'.$digits;
        }

        return preg_match('/^\d{10,15}$/', $digits) ? $digits : null;
    }

    // ── helpers ─────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * DocuSeal's test account lives in the global cloud (outside the EU): it only gets fictitious contacts. E-mails
     * of reserved domains (RFC 2606/6761) or a «+test» alias; mobiles only from the SMS test destinations.
     *
     * @param  list<array<string, mixed>>  $signers
     */
    private static function ensureFictitious(array $signers): void
    {
        foreach ($signers as $s) {
            $email = (string) ($s['email'] ?? '');
            $domain = Str::after($email, '@');
            $reserved = preg_match('/(^|\.)(example\.(com|net|org)|[a-z0-9-]+\.(test|example|invalid|localhost))$/', $domain)
                || in_array($domain, ['test', 'example', 'invalid', 'localhost'], true)
                || str_contains(Str::before($email, '@'), '+test');
            if ($email !== '' && ! $reserved) {
                throw new SigningFailed(__('DocuSeal test environment: only fictitious e-mails (example.com, .test or a +test alias), not :e.', ['e' => $email]));
            }
            if (filled($s['phone'] ?? null) && ! in_array($s['phone'], (array) config('firma.sms.test_destinations'), true)) {
                throw new SigningFailed(__('DocuSeal test environment: only the SMS test numbers, not :p.', ['p' => $s['phone']]));
            }
        }
    }

    /**
     * A document generated here only has the signature fields its DocuSeal text tags define
     * ({{Firma X;type=signature;role=X}}): every signer needs one, or DocuSeal would get a signer with nothing to sign.
     *
     * @param  list<array<string, mixed>>  $signers
     */
    private static function ensureSignatureTags(string $body, array $signers): void
    {
        preg_match_all('/\{\{([^{}]*type=signature[^{}]*)\}\}/', $body, $tags);
        $roles = array_map(fn (string $tag): string => preg_match('/(?:^|;)role=([^;]+)/', $tag, $m) ? trim($m[1]) : '', $tags[1]);
        foreach ($signers as $s) {
            if (! in_array($s['provider_role'] ?: $s['role'], $roles, true)) {
                throw new SigningFailed(__('The document has no signature field for the role :role.', ['role' => $s['provider_role'] ?: $s['role']]));
            }
        }
        // …and every signature field needs its signer, or the document could never be completed.
        $sent = array_map(fn (array $s): string => (string) ($s['provider_role'] ?: $s['role']), $signers);
        foreach (array_unique(array_filter($roles)) as $role) {
            if (! in_array($role, $sent, true)) {
                throw new SigningFailed(__('The document has a signature field for :role: add that signer.', ['role' => $role]));
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $signers
     * @return list<array<string, mixed>>
     */
    private function signers(array $signers, ?FormTemplate $template): array
    {
        $roles = collect((array) $template?->roles)->keyBy('key');
        $out = [];
        foreach ($signers as $s) {
            $email = Str::lower(trim((string) ($s['email'] ?? ''))) ?: null;
            $phone = filled($s['phone'] ?? null) ? self::phone($s['phone']) : null;
            if (blank($s['name'] ?? null) || ($email === null && $phone === null) || blank($s['role'] ?? null)) {
                throw new SigningFailed(__('Each signer needs a role, a name and an e-mail or mobile number.'));
            }
            if ($email !== null && ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new SigningFailed(__('Invalid e-mail: :e', ['e' => $email]));
            }
            if (filled($s['phone'] ?? null) && $phone === null) {
                throw new SigningFailed(__('Invalid mobile number: :p', ['p' => $s['phone']]));
            }
            if (($s['require_phone_2fa'] ?? false) && $phone === null) {
                throw new SigningFailed(__('A code by SMS needs the signer\'s mobile number.'));
            }
            $out[] = [
                'role' => (string) $s['role'], 'provider_role' => $roles[$s['role']]['docuseal_role'] ?? null,
                'name' => trim((string) $s['name']), 'email' => $email, 'phone' => $phone,
                'require_phone_2fa' => (bool) ($s['require_phone_2fa'] ?? false),
            ];
        }
        if ($out === []) {
            throw new SigningFailed(__('Add at least one signer.'));
        }

        return $out;
    }

    private static function format(mixed $value): ?string
    {
        if ($value instanceof \BackedEnum) {
            $value = $value->value;
        }
        if ($value instanceof \DateTimeInterface) {
            return $value->format('d/m/Y');
        }
        if (is_array($value) || is_object($value)) {
            return null;
        }
        if (is_numeric($value) && str_contains((string) $value, '.')) {
            $f = (float) $value;

            return number_format($f, floor($f) == $f ? 0 : 2, ',', '.');
        }

        return blank($value) ? null : trim((string) $value);
    }
}
