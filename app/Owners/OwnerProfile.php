<?php

declare(strict_types=1);

namespace App\Owners;

use App\Acquisition\GhlHandoff;
use DomainException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Liberu\RealEstate\Instructions\Models\Instruction;
use Liberu\RealEstate\Parties\Models\Party;
use Liberu\RealEstate\Properties\Models\Property;
use Liberu\RealEstate\Valuations\Models\Valuation;

/**
 * Owner 360 profile, 1:1 with the owner's Party (name, e-mail and phone stay on the Party). Prefilled from the
 * GoHighLevel contact when an acquisition is won, completed by the team in Propietarios.
 *
 * Who is an owner: a Party of type vendor, or any Party with a profile (a buyer who later brings a property).
 */
final class OwnerProfile extends Model
{
    protected $table = 'clarto_owner_profiles';

    protected $guarded = ['id'];

    public const PERSON_TYPES = ['fisica' => 'propietarios.person_types.fisica', 'juridica' => 'propietarios.person_types.juridica'];

    public const CHANNELS = ['email', 'phone', 'whatsapp', 'sms', 'post'];

    public const LANGUAGES = ['es', 'ca', 'en', 'tr', 'fr', 'de'];

    /** Current version of the privacy notice / marketing consent text (the version accepted is stored with the date). */
    public const CONSENT_VERSION = '2026-11';

    /** Instruction statuses that count as an active mandate. */
    public const ACTIVE_MANDATE = ['draft', 'pending_approval', 'approved'];

    /** CRM001 consent channels and payment methods (owner fees are charged by direct debit or paid by transfer). */
    public const CONSENT_CHANNELS = ['email', 'sms', 'phone', 'post', 'any'];

    public const PAYMENT_METHODS = ['direct_debit', 'bank_transfer'];

    /** Company owner: legal form (label in propietarios.legal_forms, wording for the contract in legal_forms_contract). */
    public const LEGAL_FORMS = ['sl', 'slu', 'sa', 'sau', 'cooperativa', 'cb', 'sc', 'asociacion', 'otra'];

    /** Governing body; «mancomunados» needs two representatives signing together. */
    public const BOARD_TYPES = ['unico', 'solidarios', 'mancomunados', 'consejo'];

    /** On what the representative acts: as a registered director or with a notarial power of attorney. */
    public const CAPACITIES = ['administrador', 'apoderado'];

    /** Id documents of a natural person (owner or representative). */
    public const PERSON_ID_TYPES = ['nif', 'nie', 'passport'];

    /** The two representatives' column prefixes. */
    public const REPRESENTATIVES = ['representative', 'representative2'];

    /** How a natural person holds the home. */
    public const HOLDER_TYPES = ['propietario', 'usufructuario'];

    /** What is kept of each of the other holders (co_owners); `key` tells one row from another when the file is edited. */
    private const CO_OWNER = ['key', 'name', 'tax_id', 'email', 'phone', 'type', 'share'];

    /** What was said by, or is only about, the person of the file: it does not pass to whoever takes their place. */
    private const PERSONAL = ['tax_id_type', 'birth_date', 'nationality', 'privacy_consent_at', 'privacy_consent_version', 'consent_source',
        'marketing_consent_at', 'marketing_consent_version', 'marketing_consent_channel'];

    protected function casts(): array
    {
        return [
            'iban' => 'encrypted',
            'co_owners' => 'encrypted:array',
            'ownership_pct' => 'float',
            'tags' => 'array',
            'postal_same_as_fiscal' => 'boolean',
            'birth_date' => 'date',
            'incorporation_date' => 'date',
            'registered_same_as_fiscal' => 'boolean',
            'representative_appointed_at' => 'date', 'representative_power_valid_until' => 'date',
            'representative2_appointed_at' => 'date', 'representative2_power_valid_until' => 'date',
            'privacy_consent_at' => 'datetime',
            'marketing_consent_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $profile): void {
            foreach (['tax_id', 'representative_tax_id', 'representative2_tax_id', 'iban'] as $field) {
                if (filled($profile->{$field})) {
                    $profile->{$field} = SpanishIds::normalize($profile->{$field});
                }
            }
            // A valid NIF/NIE/CIF sets its own type; passport and "other" are kept as chosen.
            $detected = filled($profile->tax_id) ? SpanishIds::taxIdType($profile->tax_id) : null;
            if ($detected !== null && in_array($profile->tax_id_type, [null, '', 'nif', 'nie', 'cif'], true)) {
                $profile->tax_id_type = $detected;
            } elseif (filled($profile->tax_id) && blank($profile->tax_id_type)) {
                $profile->tax_id_type = 'other';
            }
            // A representative's name in parts (contract) and whole (lists, signing); parts win when there are any.
            foreach (self::REPRESENTATIVES as $p) {
                $parts = trim(implode(' ', array_filter([$profile->{$p.'_first_name'}, $profile->{$p.'_last_name'}, $profile->{$p.'_second_last_name'}])));
                if ($parts !== '') {
                    $profile->{$p.'_name'} = $parts;
                }
                $detected = filled($profile->{$p.'_tax_id'}) ? SpanishIds::taxIdType($profile->{$p.'_tax_id'}) : null;
                if ($detected !== null && $detected !== 'cif' && in_array($profile->{$p.'_tax_id_type'}, [null, '', 'nif', 'nie'], true)) {
                    $profile->{$p.'_tax_id_type'} = $detected;
                }
            }
            foreach (['bic', 'nationality', 'fiscal_country', 'postal_country', 'registered_country'] as $field) {
                if (filled($profile->{$field})) {
                    $profile->{$field} = strtoupper(trim((string) $profile->{$field}));
                }
            }
            if ($profile->person_type === 'juridica') {   // a company has representatives, not co-owners
                $profile->forceFill(['holder_type' => null, 'ownership_pct' => null, 'co_owners' => null]);
            } elseif ($profile->isDirty('co_owners')) {
                $rows = self::cleanCoOwners((array) $profile->co_owners, (array) $profile->getOriginal('co_owners'));
                $profile->co_owners = $rows === [] ? null : $rows;
            }
        });
        // History: which fields changed (never their values: some are sensitive).
        static::saved(function (self $profile): void {
            $fields = array_values(array_diff(array_keys($profile->getChanges()), ['updated_at', 'created_at']));
            if ($fields !== [] && ! $profile->wasRecentlyCreated && ($party = $profile->party) !== null) {
                self::log($party, 'profile_updated', ['fields' => $fields]);
            }
        });
    }

    public function party(): BelongsTo
    {
        return $this->belongsTo(Party::class);
    }

    public static function canAccess(?Authenticatable $user = null): bool
    {
        $user ??= auth()->user();

        return $user !== null && method_exists($user, 'hasAdminAccess') && $user->hasAdminAccess();
    }

    /** NIF and IBAN in clear: administrators only; staff see them masked. */
    public static function canSeeSensitive(?Authenticatable $user = null): bool
    {
        $user ??= auth()->user();

        return $user !== null && (
            (method_exists($user, 'isAdmin') && $user->isAdmin())
            || (method_exists($user, 'hasRoleInAnyTeam') && $user->hasRoleInAnyTeam([(string) config('filament-shield.super_admin.name', 'super_admin'), 'admin']))
        );
    }

    public function displayTaxId(): ?string
    {
        return self::canSeeSensitive() ? $this->tax_id : SpanishIds::maskTaxId($this->tax_id);
    }

    public function displayIban(): ?string
    {
        return self::canSeeSensitive() ? SpanishIds::formatIban($this->iban) : SpanishIds::maskIban($this->iban);
    }

    /**
     * The rows as they are kept. One that comes without its `tax_id` (the form of whoever may not see it) keeps the stored one.
     *
     * @param  array<int|string, array<string, mixed>>  $rows
     * @param  array<int, array<string, mixed>>  $stored
     * @return list<array{key: string, name: string, tax_id: ?string, email: ?string, phone: ?string, type: string, share: ?float}>
     */
    public static function cleanCoOwners(array $rows, array $stored = []): array
    {
        $stored = array_column($stored, null, 'key');
        $out = [];
        foreach ($rows as $row) {
            $row = array_intersect_key((array) $row, array_flip(self::CO_OWNER));
            $row += array_intersect_key($stored[$row['key'] ?? ''] ?? [], ['tax_id' => 1]);
            $text = fn (string $field): ?string => filled($row[$field] ?? null) ? trim((string) $row[$field]) : null;
            if ($text('name') === null) {
                continue;
            }
            $out[] = ['key' => $text('key') ?? (string) Str::uuid(), 'name' => $text('name'), 'tax_id' => SpanishIds::normalize($text('tax_id')) ?: null,
                'email' => $text('email') === null ? null : mb_strtolower($text('email')), 'phone' => $text('phone'),
                'type' => in_array($row['type'] ?? null, self::HOLDER_TYPES, true) ? $row['type'] : self::HOLDER_TYPES[0],
                'share' => $text('share') === null ? null : round((float) $row['share'], 2)];
        }

        return $out;
    }

    /**
     * The other holders, by the role they sign with: «propietario_2», «propietario_3»… The person of the file is the
     * principal one and signs as «propietario».
     *
     * @return array<string, array{key: string, name: string, tax_id: ?string, email: ?string, phone: ?string, type: string, share: ?float}>
     */
    public function coOwners(): array
    {
        $out = [];
        foreach ($this->person_type === 'juridica' ? [] : array_values((array) $this->co_owners) as $i => $row) {
            $out['propietario_'.($i + 2)] = $row;
        }

        return $out;
    }

    /**
     * What is wrong with who holds a home: nobody twice (`repetido`), and the shares of each kind add up to 100 % at most. The shares are optional.
     *
     * @param  list<array<string, mixed>>  $rows  the other holders (cleanCoOwners)
     * @return array<string, string>
     */
    public static function holderProblems(array $rows, ?string $taxId, ?string $type, float $share): array
    {
        $problems = [];
        $ids = array_filter([SpanishIds::normalize($taxId), ...array_column($rows, 'tax_id')]);
        if (count($ids) !== count(array_unique($ids))) {
            $problems['repetido'] = __('propietarios.titulares.repetido');
        }
        $total = [$type ?: self::HOLDER_TYPES[0] => $share];
        foreach ($rows as $row) {
            $total[$row['type']] = ($total[$row['type']] ?? 0) + (float) $row['share'];
        }
        foreach ($total as $kind => $sum) {
            if (round($sum, 2) > 100) {
                $problems[$kind] = __('propietarios.titulares.mas_de_cien', ['tipo' => __('propietarios.titulares.tipos.'.$kind), 'total' => self::percent($sum)]);
            }
        }

        return $problems;
    }

    /** «usufructuario/a del 50 %», for a document. */
    public static function holding(?string $type, ?float $share, string $locale = 'es'): string
    {
        $type = trans('propietarios.titulares.en_contrato.'.($type ?: self::HOLDER_TYPES[0]), [], $locale);

        return $share === null ? $type : trans('propietarios.titulares.en_contrato.del', ['tipo' => $type, 'pct' => self::percent($share)], $locale);
    }

    /** «33,33» */
    public static function percent(float $share): string
    {
        return rtrim(rtrim(number_format($share, 2, ',', ''), '0'), ',');
    }

    /**
     * Another holder becomes the principal one, and the person of the file goes to their row. What is of the file and not
     * of the person (homes, mandates, addresses, account) stays; a consent is not inherited.
     *
     * @param  array{first_name: string, last_name: string, second_last_name?: ?string}  $name  a row has it whole; the file, in parts
     *
     * @throws DomainException  with the reason, to be shown
     */
    public function makePrincipal(string $key, array $name): void
    {
        DB::transaction(function () use ($key, $name): void {
            $party = $this->party;
            $rows = array_values((array) $this->co_owners);
            $at = array_search($key, array_column($rows, 'key'), true);
            if ($at === false || $party === null) {
                throw new DomainException(__('propietarios.titulares.ya_no_esta'));
            }
            $new = $rows[$at];
            if ($new['tax_id'] !== null && ($taken = self::query()->where('team_id', $this->team_id)->where('tax_id', $new['tax_id'])->whereKeyNot($this->getKey())->first()) !== null) {
                throw new DomainException(__('propietarios.validation.tax_id_taken', ['name' => $taken->party?->name ?? '#'.$taken->party_id]));
            }
            $whole = fn (array $parts): string => trim(implode(' ', array_filter(array_map(fn (?string $part): string => trim((string) $part), $parts))));
            $before = $whole([$this->first_name, $this->last_name, $this->second_last_name]) ?: (string) $party->name;
            $rows[$at] = ['key' => (string) Str::uuid(), 'name' => $before, 'tax_id' => $this->tax_id, 'email' => $party->email, 'phone' => $party->phone,
                'type' => $this->holder_type, 'share' => $this->ownership_pct];
            $now = $whole([$name['first_name'], $name['last_name'], $name['second_last_name'] ?? null]);
            $this->forceFill([
                ...array_fill_keys(self::PERSONAL, null),
                'first_name' => $name['first_name'], 'last_name' => $name['last_name'], 'second_last_name' => $name['second_last_name'] ?? null,
                'tax_id' => $new['tax_id'], 'holder_type' => $new['type'], 'ownership_pct' => $new['share'], 'co_owners' => $rows,
                'consent_evidence' => filled($this->consent_evidence) ? $this->consent_evidence."\n\n".__('propietarios.titulares.prueba', ['date' => now('Europe/Madrid')->format('d/m/Y H:i'), 'antes' => $before, 'ahora' => $now], 'es') : null,
            ])->save();
            $party->fill(['name' => $now, 'email' => $new['email'], 'phone' => $new['phone']])->save();
            self::log($party, 'principal_changed');
        });
    }

    /** «Calle Mayor 1, 46500 Sagunto, Valencia/València» (+ country when not ES) of the fiscal or postal address, or null. */
    public function addressLine(string $prefix): ?string
    {
        $line = implode(', ', array_filter([
            $this->{$prefix.'_address'},
            trim($this->{$prefix.'_postal_code'}.' '.$this->{$prefix.'_city'}),
            $this->{$prefix.'_province'},
            filled($this->{$prefix.'_country'}) && $this->{$prefix.'_country'} !== 'ES' ? $this->{$prefix.'_country'} : null,
        ]));

        return $line !== '' ? $line : null;
    }

    /** Where to write to the owner: the postal address when it differs from the fiscal one, else the fiscal one. */
    public function noticeAddressLine(): ?string
    {
        return ($this->postal_same_as_fiscal ?? true) ? $this->addressLine('fiscal') : ($this->addressLine('postal') ?? $this->addressLine('fiscal'));
    }

    /** Owner code, like CRM001's "CL-000001". */
    public function code(): ?string
    {
        return $this->exists ? 'PR-'.str_pad((string) $this->getKey(), 6, '0', STR_PAD_LEFT) : null;
    }

    /** Value of a GHL contact custom field by its annex-A key (id from config ghl.contact_fields or found by key), or null. */
    public static function ghlField(array $contact, string $name): ?string
    {
        return (new \App\Acquisition\GhlClient)->value($contact, 'contact', $name);
    }

    /** @return Builder owners (party_id) with homes for sale and none to let */
    public static function onlySelling(): Builder
    {
        $homes = fn (string $is): Builder => Instruction::query()->toBase()->select('party_id')->whereNotNull('party_id')->whereNull('deleted_at')
            ->whereIn('property_id', Property::query()->toBase()->select('id')->where('deal_type', $is, 'sale'));

        return $homes('=')->whereNotIn('party_id', $homes('!='));
    }

    /**
     * Data still missing before a mandate can be signed and billed (translation keys of the fields).
     *
     * @return list<string>
     */
    public function missingFields(?Party $party = null): array
    {
        $party ??= $this->party;
        $missing = [];
        $required = [
            'tax_id' => $this->tax_id,
            'fiscal_address' => $this->fiscal_address && $this->fiscal_postal_code && $this->fiscal_city,
            'email' => $party?->email,
            'phone' => $party?->phone,
            'preferred_channel' => $this->preferred_channel,
            'privacy_consent_at' => $this->privacy_consent_at,
            'iban' => blank($this->iban) && $this->party_id !== null && self::onlySelling()->where('party_id', $this->party_id)->exists() ? 'no' : $this->iban,   // only a landlord is paid through us
        ];
        if ($this->person_type === 'juridica') {
            $required += ['legal_name' => $this->legal_name, 'legal_form' => $this->legal_form, 'board_type' => $this->board_type,
                'representative_name' => $this->representative_name, 'representative_tax_id' => $this->representative_tax_id,
                'representative_position' => $this->representative_position, 'representative_capacity' => $this->representative_capacity];
            if ($this->board_type === 'mancomunados') {
                $required += ['representative2_name' => $this->representative2_name, 'representative2_tax_id' => $this->representative2_tax_id];
            }
        } else {
            $required += ['first_name' => $this->first_name, 'last_name' => $this->last_name];
        }
        if ($this->payment_method === 'direct_debit') {
            $required += ['iban_holder' => $this->iban_holder];
        }
        foreach ($required as $field => $value) {
            if (blank($value)) {
                $missing[] = $field;
            }
        }

        return $missing;
    }

    /**
     * Possible duplicates (CRM001 rule): parties of the team with the same id document, e-mail, phone (last nine
     * digits) or company name. Creating an owner that has any asks for confirmation.
     *
     * @return Collection<int, Party>
     */
    public static function duplicates(int|string|null $teamId, ?string $email, ?string $phone, ?string $taxId, ?string $legalName = null): Collection
    {
        $email = strtolower(trim((string) $email));
        $phone = SpanishIds::phoneKey($phone);
        $taxId = SpanishIds::normalize($taxId);
        $legalName = trim((string) $legalName);
        $team = fn () => Party::query()->where('team_id', $teamId);

        $ids = collect()
            ->merge($email === '' ? [] : $team()->whereRaw('lower(email) = ?', [$email])->pluck('id'))
            // ponytail: phones compared in PHP over the team's parties; add a normalised phone column if they reach tens of thousands.
            ->merge(strlen($phone) < 6 ? [] : $team()->whereNotNull('phone')->get(['id', 'phone'])->filter(fn (Party $p): bool => SpanishIds::phoneKey($p->phone) === $phone)->pluck('id'))
            ->merge($taxId === '' && $legalName === '' ? [] : self::query()->where('team_id', $teamId)
                ->where(fn ($q) => $q->when($taxId !== '', fn ($q) => $q->where('tax_id', $taxId))
                    ->when($legalName !== '', fn ($q) => $q->orWhereRaw('lower(legal_name) = ?', [mb_strtolower($legalName)])))
                ->pluck('party_id'));

        return $ids->isEmpty() ? collect() : $team()->whereIn('id', $ids->unique())->get();
    }

    /** The owner's profile, created (blank) the first time it is needed. */
    public static function for(Party $party, string $source = 'panel'): self
    {
        return self::query()->firstOrCreate(['party_id' => $party->getKey()], ['team_id' => $party->team_id, 'source' => $source]);
    }

    /**
     * Fills the blanks of the profile from a GoHighLevel contact; never overwrites what the team has entered.
     *
     * @param  array<string, mixed>  $contact
     */
    public function prefillFromGhl(array $contact): self
    {
        $taxId = self::ghlField($contact, 'nif');
        $taxIdType = SpanishIds::taxIdType($taxId);
        $company = trim((string) ($contact['companyName'] ?? ''));
        $language = strtolower(substr((string) (self::ghlField($contact, 'idioma') ?? ''), 0, 2));
        // GHL dropdown labels («WhatsApp», «Teléfono», «Correo electrónico») or our codes (L-10).
        $channel = ['whatsapp' => 'whatsapp', 'teléfono' => 'phone', 'telefono' => 'phone', 'correo electrónico' => 'email', 'correo electronico' => 'email']
            [mb_strtolower(trim((string) (self::ghlField($contact, 'canal_preferido') ?? '')))] ?? strtolower((string) (self::ghlField($contact, 'canal_preferido') ?? ''));
        // Consents recorded with the valuation request (L-10): processing (privacy) and commercial, with date and version.
        $date = fn (?string $v): ?\Illuminate\Support\Carbon => filled($v) ? rescue(fn () => \Illuminate\Support\Carbon::parse((string) $v), null, false) : null;
        $mailOk = self::ghlField($contact, 'consentimiento_comercial_email') === 'Sí';
        $whatsAppOk = self::ghlField($contact, 'consentimiento_comercial_whatsapp') === 'Sí';
        $marketingAt = $mailOk ? $date(self::ghlField($contact, 'consentimiento_comercial_email_fecha')) : ($whatsAppOk ? $date(self::ghlField($contact, 'consentimiento_comercial_whatsapp_fecha')) : null);
        $postalCode = trim((string) ($contact['postalCode'] ?? ''));
        $country = strtoupper(substr(trim((string) ($contact['country'] ?? '')), 0, 2));
        // Spain: GHL's town in the INE's standard form (App\Support\Places), when it is a municipality of the postcode's province.
        $official = in_array($country, ['', 'ES'], true) ? \App\Support\Places::official($contact['city'] ?? null, null, $postalCode)[0] : null;
        $values = [
            'person_type' => $taxIdType === 'cif' || ($company !== '' && blank($contact['firstName'] ?? null)) ? 'juridica' : null,
            'first_name' => trim((string) ($contact['firstName'] ?? '')),
            'last_name' => trim((string) ($contact['lastName'] ?? '')),
            'legal_name' => $company,
            'tax_id_type' => $taxIdType,
            'tax_id' => $taxIdType !== null ? SpanishIds::normalize($taxId) : null,   // an invalid NIF is not copied
            'fiscal_address' => trim((string) ($contact['address1'] ?? '')),
            'fiscal_postal_code' => $postalCode,
            'fiscal_city' => $official['nombre'] ?? trim((string) ($contact['city'] ?? '')),
            'fiscal_city_ine' => blank($this->fiscal_city) || $this->fiscal_city === ($official['nombre'] ?? null) ? ($official['ine'] ?? null) : null,
            // Spain: the province follows from the postcode (GHL's free-text "state" only abroad).
            'fiscal_province' => in_array($country, ['', 'ES'], true) ? SpanishIds::provinceForPostalCode($postalCode) : trim((string) ($contact['state'] ?? '')),
            'fiscal_country' => $country,
            'preferred_language' => in_array($language, self::LANGUAGES, true) ? $language : null,
            'preferred_channel' => in_array($channel, self::CHANNELS, true) ? $channel : null,
            'privacy_consent_at' => $date(self::ghlField($contact, 'consentimiento_tratamiento_fecha')),
            'privacy_consent_version' => self::ghlField($contact, 'consentimiento_tratamiento_version'),
            'consent_source' => self::ghlField($contact, 'consentimiento_origen'),
            'marketing_consent_at' => $marketingAt,
            'marketing_consent_version' => $marketingAt !== null ? self::ghlField($contact, 'consentimiento_comercial_version') : null,
            // ponytail: CONSENT_CHANNELS has no «whatsapp»: e-mail consent is the channel, WhatsApp is kept in the evidence text
            'marketing_consent_channel' => $mailOk ? 'email' : null,
            'consent_evidence' => $marketingAt !== null ? mb_substr(trim(($whatsAppOk ? "WhatsApp: Sí\n" : '').self::ghlField($contact, 'consentimiento_comercial_texto')), 0, 2000) ?: null : null,
        ];
        foreach ($values as $field => $value) {
            if (filled($value) && (blank($this->{$field}) || ($field === 'fiscal_country' && blank($this->fiscal_address)))) {
                $this->{$field} = $value;
            }
        }
        if ($taxId !== null && $taxIdType === null) {
            $this->notes = trim($this->notes."\n".__('propietarios.ghl_invalid_tax_id', ['value' => $taxId]));
        }
        $tags = array_values(array_unique(array_merge((array) $this->tags, array_map('strval', (array) ($contact['tags'] ?? [])))));
        $this->tags = $tags === [] ? null : $tags;
        $this->save();

        return $this;
    }

    /** @return Collection<int, int> ids of the properties this owner brought (mandates, valuations, GHL files) */
    public static function propertyIds(Party $party): Collection
    {
        $id = $party->getKey();

        return Instruction::query()->where('party_id', $id)->whereNotNull('property_id')->pluck('property_id')
            ->merge(Valuation::query()->where('party_id', $id)->whereNotNull('property_id')->pluck('property_id'))
            ->merge(GhlHandoff::query()->where('party_id', $id)->whereNotNull('property_id')->pluck('property_id'))
            ->map(fn ($v): int => (int) $v)->unique()->values();
    }

    /** @param array<string, mixed> $properties */
    public static function log(Party $party, string $event, array $properties = []): void
    {
        activity('propietarios')->performedOn($party)->causedBy(auth()->user())->event($event)->withProperties($properties)->log($event);
    }
}
