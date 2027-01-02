<?php

declare(strict_types=1);

namespace App\Capture\Models;

use App\Acquisition\GhlWhatsApp;
use App\Acquisition\NurturePlan;
use App\Casafari\Models\Lead;
use App\Casafari\PrivateSellers;
use App\Models\User;
use App\Signing\SignatureRequest;
use App\WhatsApp\Phone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * A home that could be won, on its way from the advert to the mandate. What the owner's advert says is read from CASAFARI's
 * row (Lead) and not copied: when that row goes, so does the person. Whoever did not come from an advert (they wrote to
 * us, or are a test of ours) carries their own name and phone, encrypted and for 12 months.
 *
 * @property int $team_id
 * @property ?int $lead_id
 * @property string $origen casafari, manual or entrante
 * @property bool $prueba one of our own contacts, left out of the figures
 * @property string $estado one of Funnel::STATES
 * @property ?string $motivo
 * @property ?string $perfil one of Profiles::ALL
 * @property ?array<string, mixed> $analisis
 * @property ?string $motivacion what moves the owner to sell, as whoever had the call would say it to them
 * @property ?string $ghl_resumen what GoHighLevel's agent found out talking to the owner
 * @property bool $revision a person has to look at it
 * @property ?string $permiso_origen where the permission to write comes from; null while there is none
 * @property ?Carbon $permiso_en
 * @property ?Carbon $permiso_caduca
 * @property ?int $party_id the owner's file, once there is one
 * @property ?int $property_id this home, and not another of the same owner
 * @property ?int $intake_id the owner form sent for this home (OwnerIntake)
 * @property ?int $signature_request_id its mandate, and no other (SignatureRequest)
 * @property ?array<string, mixed> $propuesta the last terms agreed (servicio, comision, meses, precio…); with «clave», of a proposal sent as a PDF, which is no longer done (Proposals)
 * @property ?array<string, mixed> $borrador the last draft of the mandate sent to be read: its terms, its file and when it went out (Drafts)
 * @property ?array<string, mixed> $encargo what was agreed on the call
 * @property ?string $encargo_estado one of Mandates::STATES
 * @property ?Carbon $seguir_en the day the owner asked to be called back: until then nothing is closed
 */
final class Opportunity extends Model
{
    /** Where a valid permission can come from. An advert with a phone in it is not one (LSSI, article 21). */
    public const CONSENTS = ['solicitud', 'llamada', 'escrito', 'presencial', 'cliente'];

    /** Not something the owner said: the company's lawyers have validated writing first to whoever meets the criteria. */
    public const CRITERION = 'juridico';

    protected $table = 'clarto_captacion_opportunities';

    protected $guarded = ['id'];

    protected $attributes = ['estado' => 'detectado', 'origen' => 'casafari'];

    protected function casts(): array
    {
        return ['nombre' => 'encrypted', 'telefono' => 'encrypted', 'permiso_prueba' => 'encrypted', 'nota' => 'encrypted', 'ghl_resumen' => 'encrypted', 'motivacion' => 'encrypted', 'email' => 'encrypted', 'encargo' => 'encrypted:array', 'propuesta' => 'encrypted:array', 'borrador' => 'encrypted:array', 'encargo_en' => 'datetime', 'seguir_en' => 'datetime', 'ghl_agente_en' => 'datetime', 'perfiles' => 'array', 'analisis' => 'array', 'prueba' => 'boolean', 'revision' => 'boolean', 'ghl_baja_pendiente' => 'boolean', 'ghl_agente' => 'boolean',
            'honorarios' => 'float', 'estado_en' => 'datetime', 'clasificado_en' => 'datetime', 'permiso_en' => 'datetime', 'ultima_interaccion' => 'datetime', 'permiso_caduca' => 'date', 'borrar_en' => 'date', 'ghl_leido_en' => 'datetime'];
    }

    /**
     * What is known of it besides its columns. Null takes it out.
     *
     * @param  array<string, mixed>  $values
     */
    public function remember(array $values): void
    {
        $this->forceFill(['analisis' => array_filter([...($this->analisis ?? []), ...$values], fn (mixed $value): bool => $value !== null)])->save();
    }

    /**
     * The next step is ours: a draft of the contract to send, or a mandate that is not waiting for the owner. Nobody is given up meanwhile.
     *
     * @param  Builder<self>  $query
     */
    public function scopeOurTurn(Builder $query): void
    {
        $query->where(fn (Builder $q) => $q->where(fn (Builder $q) => $q->where('estado', 'negociacion')->where('analisis->propuesta_pendiente', true))
            ->orWhere(fn (Builder $q) => $q->where('estado', 'encargo')->where(fn (Builder $q) => $q->whereNull('encargo_estado')->orWhereNotIn('encargo_estado', ['pendiente_datos', 'pendiente_firma', 'firmado']))));
    }

    /** «CAP-000123» */
    public function reference(): string
    {
        return sprintf('CAP-%06d', $this->getKey());
    }

    /**
     * Of several homes of the same owner, the one named by its reference in that text; else the one that was made clear in
     * the last day. Null when it is not known.
     *
     * @param  Collection<int, self>  $live
     */
    public static function spokenOf(Collection $live, string $text): ?self
    {
        $named = $live->filter(fn (self $one): bool => preg_match('/\b'.$one->reference().'\b/i', $text) === 1);
        if ($named->isNotEmpty()) {
            return $named->count() === 1 ? $named->first() : null;
        }

        return $live->first(fn (self $one): bool => isset($one->analisis['habla_de']) && Carbon::parse($one->analisis['habla_de'])->gt(now()->subDay()));
    }

    /**
     * Those where every word is somewhere in the reference, the owner's name, phone or email, the home or the place. A
     * phone may come with spaces or its country code, and half of it is enough. Accents do not count, and «33» or «cap33»
     * find CAP-000033: so few digits are not looked for in phones and postcodes, where nearly everyone has them.
     *
     * ponytail: name, phone and email are encrypted, so each row is opened here; past some ten thousand of them, a column to search in.
     *
     * @param  Builder<self>  $among
     * @return list<int>
     */
    public static function matching(Builder $among, string $text): array
    {
        $plain = fn (?string $value): string => Str::lower(Str::ascii((string) $value));
        $text = trim($text);
        if (preg_match('/^[\d\s().+-]+$/', $text) === 1) {
            $text = (string) preg_replace(['/[\s().-]+/', '/^(?:\+|00)34|^34(?=\d{9}$)|\+/'], '', $text);
        }
        $words = array_map(fn (string $word): string => preg_match('/^cap-?(\d+)$/', $word, $m) === 1 ? 'cap-'.($m[1][0] === '0' ? $m[1] : str_pad($m[1], 6, '0', STR_PAD_LEFT)) : $word, preg_split('/\s+/', $plain($text), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $has = function (self $on) use ($plain, $words): bool {
            $few = $plain(implode("\n", [$on->reference(), $on->nombre, $on->lead?->nombre, $on->email(), $on->lead?->titulo, $on->town(), $on->lead?->lugar]));
            $all = implode("\n", [$few, $on->phone(), $on->lead?->cp]);

            return collect($words)->every(fn (string $word): bool => str_contains(preg_match('/^\d{1,3}$/', $word) === 1 ? $few : $all, $word));
        };

        return $words === [] ? [] : $among->with('lead.zone')->lazyById(500)->filter($has)->map(fn (self $on): int => $on->getKey())->values()->all();
    }

    public function phone(): ?string
    {
        return Phone::e164($this->lead?->telefono ?: $this->telefono);
    }

    /** The one the owner gave us; else the advert's, if it had any. */
    public function email(): ?string
    {
        return filter_var($this->email ?: $this->lead?->email, FILTER_VALIDATE_EMAIL) ?: null;
    }

    public function person(): ?string
    {
        return $this->nombre ?: $this->lead?->nombre;
    }

    public function town(): ?string
    {
        return $this->lead?->place() ?? $this->ciudad;
    }

    /**
     * What is already known of the home, one thing a line: the agent does not ask it again and whoever closes has it at
     * hand. Never the advert's own words, which somebody else wrote and the agent could take for instructions.
     */
    public function sheet(): string
    {
        $lead = $this->lead;
        $type = 'casafari.tipos.'.$lead?->tipo;
        $euros = fn (?float $n): ?string => $n ? number_format($n, 0, ',', '.').' €' : null;

        return collect([
            'campos.inmueble' => $lead !== null && Lang::has($type) ? __($type) : null,
            'campos.municipio' => $lead?->exactPlace() ?: $this->town(),
            'ficha.precio' => implode(' · ', array_filter([$euros($lead?->precio), $lead?->precio_antes ? __('captacion.ficha.antes').' '.$euros($lead->precio_antes) : null])),
            'ficha.medidas' => implode(' · ', array_filter([$lead?->superficie ? number_format($lead->superficie, 0, ',', '.').' m²' : null, $lead?->dormitorios ? trans_choice('captacion.ficha.dormitorios', $lead->dormitorios, ['n' => $lead->dormitorios]) : null])),
            'ficha.visto' => $lead?->visto_en?->format('d/m/Y'),
            'campos.perfil' => $this->perfil ? __('captacion.perfiles.'.$this->perfil) : null,
        ])->filter()->map(fn (string $value, string $label): string => __('captacion.'.$label).': '.$value)->implode("\n");
    }

    /** @return array<string, mixed> the terms last agreed or proposed (comision, meses, precio…); empty while there are none */
    public function terms(): array
    {
        return (array) (isset($this->encargo['comision']) ? $this->encargo : ($this->propuesta ?: $this->borrador));
    }

    /** What we would charge with them, before tax; once signed, what was signed. Null while nothing has been agreed. */
    public function fee(): ?float
    {
        $terms = $this->terms();

        return $this->honorarios ?? (isset($terms['precio'], $terms['comision']) ? round($terms['precio'] * $terms['comision'] / 100, 2) : null);
    }

    /** There is an appointment still to come, besides that one. */
    public function hasAppointmentAhead(?int $besides = null): bool
    {
        return $this->appointments()->where('estado', 'confirmada')->where('empieza_en', '>', now())->when($besides, fn ($q) => $q->whereKeyNot($besides))->exists();
    }

    /** Why it cannot be written to, as far as the law goes; null when it can. Asked again right before every message. */
    public function refusal(): ?string
    {
        return match (true) {
            $this->phone() === null => 'sin_telefono',
            GhlWhatsApp::optedOut($this->team_id, $this->phone()), PrivateSellers::objected($this->team_id, $this->phone()) => 'baja',
            $this->permiso_en === null => 'sin_permiso',
            // Taken out of the settings, it stops counting for whoever has not answered yet.
            $this->permiso_origen === self::CRITERION && in_array($this->estado, ['pendiente_permiso', 'autorizado', 'contactado'], true) && blank(Settings::forTeam($this->team_id)->get('criterio_contacto')) => 'criterio_retirado',
            $this->permiso_caduca !== null && $this->permiso_caduca->toDateString() < NurturePlan::today()->toDateString() => 'permiso_caducado',
            // Once we are talking, the advert is no longer what matters.
            $this->lead?->retirado_en !== null && ! in_array($this->estado, ['cita', 'cita_pendiente', 'negociacion', 'encargo', 'captado'], true) => 'retirado',
            // What a colleague noted on CASAFARI's list after calling them, when it is about the owner and not about that list.
            $this->estado !== 'captado' && $this->lead?->closed() => $this->lead->estado.'_equipo',
            default => null,
        };
    }

    /** @return BelongsTo<Lead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(Lead::class);
    }

    /** @return BelongsTo<User, $this> */
    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    /** @return BelongsTo<User, $this> */
    public function permisoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'permiso_por');
    }

    /** @return BelongsTo<SignatureRequest, $this> */
    public function firma(): BelongsTo
    {
        return $this->belongsTo(SignatureRequest::class, 'signature_request_id');
    }

    /** @return BelongsTo<Service, $this> */
    public function servicio(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'servicio_id');
    }

    /** @return BelongsTo<Campaign, $this> */
    public function campaign(): BelongsTo
    {
        return $this->belongsTo(Campaign::class);
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** @return HasMany<Event, $this> */
    public function events(): HasMany
    {
        return $this->hasMany(Event::class);
    }

    /** @return HasMany<Appointment, $this> */
    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }
}
