<?php

declare(strict_types=1);

namespace App\Collaborators;

use App\Models\User;
use App\Support\PropertyReferences;
use App\WhatsApp\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;
use Liberu\Foundation\Organizations\Models\Team;

/**
 * Colaborador externo de CLARTO (agente o empresa). Solo ve lo que CollaboratorAccess le concede: los inmuebles
 * asignados explícitamente y lo que otros módulos registren (solicitudes de búsqueda y sus respuestas).
 *
 * @property int $id
 * @property int $team_id
 * @property string $kind persona|empresa
 * @property string $name
 * @property ?string $email
 * @property ?string $whatsapp
 * @property string $locale
 * @property ?int $owner_id
 * @property ?int $user_id
 * @property string $status pendiente|activo|baja
 * @property ?string $reference_code «CL1»: prefix of the references of the properties it brings (assigned once)
 * @property ?list<string> $portals portals (config/portales.php keys) its properties may be sent to: «Portales» tab, none by default
 */
final class Collaborator extends Model
{
    public const KINDS = ['persona', 'empresa'];

    /** Languages of the collaborator's panel and notices (lang/{es,en,tr}/colaboradores.php, solicitudes.php). */
    public const LOCALES = ['es', 'en', 'tr'];

    public const PENDING = 'pendiente';

    public const ACTIVE = 'activo';

    public const INACTIVE = 'baja';

    public const STATUSES = [self::PENDING, self::ACTIVE, self::INACTIVE];

    protected $table = 'clarto_collaborators';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'contacts' => 'array',
            'portals' => 'array',
            'invited_at' => 'datetime',
            'activated_at' => 'datetime',
            'deactivated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        // «CL1», «CL2»…: the prefix of the references of the properties it brings (PropertyReferences). Never changes.
        self::creating(function (self $c): void {
            if (blank($c->reference_code)) {
                $c->reference_code = PropertyReferences::nextCollaboratorCode();
            }
        });
        self::replicating(fn (self $copy) => $copy->reference_code = null);   // a copy is another collaborator
        self::saving(function (self $c): void {
            $c->email = filled($c->email) ? Str::lower(trim((string) $c->email)) : null;
            $c->whatsapp = filled($c->whatsapp) ? (Phone::e164($c->whatsapp) ?? $c->whatsapp) : null;
            // Address in parts (INE municipality): the contract's one line follows them; without them it stays as saved.
            if (filled($c->address_street)) {
                $province = \App\Support\Places::province($c->address_city_ine);
                $c->address = implode(', ', array_filter([trim((string) $c->address_street), trim($c->address_postal_code.' '.$c->address_city), $province]));
            }
        });
        // The panel (SetLocale), its manual and the password e-mails follow users.locale: keep it on the collaborator's language.
        self::saved(function (self $c): void {
            if ($c->user_id !== null && filled($c->locale) && ($c->wasChanged('locale') || $c->wasChanged('user_id'))) {
                User::query()->whereKey($c->user_id)->update(['locale' => $c->locale]);
            }
        });
    }

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** Ticked in its «Portales» tab (a decision of the team, tied to the contract). Nothing is allowed by default. */
    public function allowsPortal(string $key): bool
    {
        return in_array($key, (array) ($this->portals ?? []), true);
    }

    /** «CL1»: assigned when created; a collaborator from before the references gets it the first time it is needed. */
    public function referenceCode(): string
    {
        if (blank($this->reference_code)) {
            $this->forceFill(['reference_code' => PropertyReferences::nextCollaboratorCode()])->saveQuietly();
        }

        return (string) $this->reference_code;
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(CollaboratorProperty::class);
    }

    /** Documents sent to this collaborator for signature (the collaboration agreement…). */
    public function signatureRequests(): HasMany
    {
        return $this->hasMany(\App\Signing\SignatureRequest::class);
    }

    public function activeAssignments(): HasMany
    {
        return $this->assignments()->whereNull('revoked_at');
    }

    public function notices(): HasMany
    {
        return $this->hasMany(CollaboratorNotice::class);
    }

    /** «Importación de inmuebles» settings (feed / web); see App\Collaborators\Import. */
    public function import(): HasOne
    {
        return $this->hasOne(Import\CollaboratorImport::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::ACTIVE);
    }

    /** Puede recibir avisos y entrar al panel (no dado de baja). Un colaborador «pendiente» recibe avisos aunque aún no haya activado su cuenta. */
    public function isEnabled(): bool
    {
        return $this->status !== self::INACTIVE;
    }

    public function firstName(): string
    {
        if ($this->kind === 'empresa') {
            $contact = collect($this->contacts ?? [])->first(fn (array $c): bool => filled($c['name'] ?? null));

            return $contact ? Str::before(trim((string) $contact['name']), ' ') : $this->name;
        }

        return Str::before(trim($this->name), ' ') ?: $this->name;
    }

    /** El colaborador del equipo con este correo o WhatsApp (para vincular respuestas entrantes). Null si no hay uno solo. */
    public static function findByAddress(int|string $teamId, ?string $phone = null, ?string $email = null): ?self
    {
        $phone = Phone::e164($phone);
        $email = filled($email) ? Str::lower(trim($email)) : null;
        if ($phone === null && $email === null) {
            return null;
        }
        $found = self::query()->where('team_id', $teamId)->where('status', '!=', self::INACTIVE)
            ->where(fn (Builder $q) => $q->when($phone, fn ($q) => $q->orWhere('whatsapp', $phone))->when($email, fn ($q) => $q->orWhere('email', $email)))
            ->limit(2)->get();

        return $found->count() === 1 ? $found->first() : null;
    }

    /**
     * Whether this phone or e-mail belongs to any collaborator of the team (active or not, main address or a company
     * contact). Owner's rule: nothing about collaborators leaves the SaaS — the GoHighLevel hooks skip these addresses.
     */
    public static function ownsAddress(int|string|null $teamId, ?string $phone = null, ?string $email = null): bool
    {
        $phone = Phone::e164($phone);
        $email = filled($email) ? Str::lower(trim($email)) : null;
        if ($teamId === null || ($phone === null && $email === null)) {
            return false;
        }

        return self::query()->where('team_id', $teamId)->get(['whatsapp', 'email', 'contacts'])
            ->contains(fn (self $c): bool => ($phone !== null && ($c->whatsapp === $phone || collect($c->contacts ?? [])->contains(fn (array $k): bool => Phone::e164($k['phone'] ?? null) === $phone)))
                || ($email !== null && ($c->email === $email || collect($c->contacts ?? [])->contains(fn (array $k): bool => Str::lower(trim((string) ($k['email'] ?? ''))) === $email))));
    }

    /** Auditoría (activity_log 'colaboradores'): quién creó, asignó, modificó, compartió o cerró. */
    public static function log(Model $subject, string $event, array $properties = []): void
    {
        rescue(fn () => activity('colaboradores')->performedOn($subject)->causedBy(auth()->user())->event($event)->withProperties($properties)->log($event), report: true);
    }
}
