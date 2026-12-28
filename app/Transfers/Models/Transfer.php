<?php

declare(strict_types=1);

namespace App\Transfers\Models;

use App\Documents\RecordDocument;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * The file of a business that changes hands. App\Transfers\Transfers is what writes it. Amounts are decimal strings with
 * a point, as in the quotes; what the business earns and what concerns its staff is encrypted.
 *
 * @property int $team_id
 * @property string $referencia
 * @property ?int $user_id who carries it
 * @property string $estado one of STATES
 * @property string $nombre
 * @property ?string $razon_social
 * @property ?string $nif
 * @property ?string $actividad
 * @property ?string $cnae
 * @property ?string $direccion
 * @property ?string $municipio
 * @property ?string $municipio_ine
 * @property ?string $provincia
 * @property ?string $procedencia one of SOURCES
 * @property ?int $property_id
 * @property ?array<string, string> $precios of PRICES
 * @property ?array<string, string> $local of PREMISES
 * @property ?array<string, array{valor: string, grado: string}> $economia of ECONOMY, each with one of GRADES
 * @property ?array<string, string> $laboral of STAFF
 * @property ?string $notas
 * @property ?list<array{at: string, user_id: ?int, nombre: ?string, que: string, datos: array<string, mixed>}> $historial
 */
final class Transfer extends Model
{
    public const STATES = ['preparacion', 'disponible', 'negociacion', 'cerrado', 'descartado'];

    public const SOURCES = ['cliente', 'recomendacion', 'web', 'portal', 'llamada', 'visita', 'colaborador', 'otra'];

    /** How far a figure can be relied on. */
    public const GRADES = ['declarado', 'documentado', 'verificado'];

    /** What each group holds => its kind, which App\Transfers\Transfers::value() reads; a list is what can be chosen. */
    public const PRICES = ['solicitado' => 'importe', 'recomendado' => 'importe', 'negociado' => 'importe', 'definitivo' => 'importe'];

    /** Whose price it is (App\Transfers\Fees\Calculator::ORIGINS) => which of PRICES. */
    public const ORIGINS = ['inicial' => 'solicitado', 'recomendado' => 'recomendado', 'definitivo' => 'definitivo'];

    public const PREMISES = [
        'tenencia' => ['propiedad', 'alquiler'], 'fin_contrato' => 'fecha', 'renta' => 'importe', 'fianza' => 'importe', 'garantias' => 'largo', 'cesion' => 'largo',
        'licencia' => 'texto', 'otras_licencias' => 'texto', 'terraza' => 'texto', 'superficie' => 'numero', 'aforo' => 'numero', 'limitaciones' => 'largo',
    ];

    public const ECONOMY = [
        'facturacion' => 'importe', 'beneficio' => 'saldo', 'ebitda' => 'saldo', 'gastos_fijos' => 'importe', 'alquiler' => 'importe', 'existencias' => 'importe',
        'maquinaria' => 'importe', 'mobiliario' => 'importe', 'fondo_comercio' => 'importe', 'deudas' => 'importe', 'financiacion_pendiente' => 'importe', 'inversiones' => 'importe',
    ];

    public const STAFF = ['trabajadores' => 'numero', 'antiguedad' => 'texto', 'coste' => 'importe', 'convenio' => 'texto', 'sucesion' => 'largo', 'contingencias' => 'largo'];

    /** changes() when whoever is changing it read it, if they say so: App\Transfers\Transfers refuses to write over what they have not seen. */
    public ?int $read = null;

    protected $table = 'clarto_transfers';

    protected $guarded = ['id'];

    protected $attributes = ['estado' => 'preparacion'];

    protected function casts(): array
    {
        return ['user_id' => 'integer', 'property_id' => 'integer', 'precios' => 'array', 'local' => 'array', 'economia' => 'encrypted:array', 'laboral' => 'encrypted:array', 'historial' => 'array'];
    }

    protected static function booted(): void
    {
        self::creating(function (self $transfer): void {
            if ($transfer->getAttribute('referencia') === null) {
                $transfer->referencia = Quote::nextReference((int) $transfer->team_id, 'TN');
            }
        });
    }

    /**
     * How many times what is in its form has changed. People, documents and signatures leave their lines in the history as
     * well, but do not count: they are changed beside the form, by whoever has it open.
     */
    public function changes(): int
    {
        return count(array_filter($this->historial ?? [], fn (array $line): bool => in_array($line['que'], ['creado', 'guardado'], true)));
    }

    /**
     * Adds a line to its history, without saving. With the row locked (App\Transfers\Transfers::lock), or a line written
     * at the same time would be lost.
     *
     * @param  array<string, mixed>  $datos
     */
    public function log(string $que, ?User $by, array $datos = []): void
    {
        $this->historial = [...($this->historial ?? []), ['at' => now()->toIso8601String(), 'user_id' => $by?->getKey(), 'nombre' => $by?->name, 'que' => $que, 'datos' => $datos]];
    }

    /** The latest price there is, to be read: the final one, the one being negotiated, ours or the one asked for. */
    public function price(): ?string
    {
        return $this->precios['definitivo'] ?? $this->precios['negociado'] ?? $this->precios['recomendado'] ?? $this->precios['solicitado'] ?? null;
    }

    /**
     * The price its fees go by and whose it is. The one being negotiated never counts.
     *
     * @return ?array{origen: string, precio: string}
     */
    public function basis(): ?array
    {
        foreach (array_reverse(self::ORIGINS) as $origin => $field) {
            if (isset($this->precios[$field])) {
                return ['origen' => $origin, 'precio' => $this->precios[$field]];
            }
        }

        return null;
    }

    /** @return HasMany<Person, $this> */
    public function people(): HasMany
    {
        return $this->hasMany(Person::class)->orderBy('id');
    }

    /** @return HasMany<DocumentRequest, $this> */
    public function requests(): HasMany
    {
        return $this->hasMany(DocumentRequest::class);
    }

    /** @return HasMany<Quote, $this> */
    public function quotes(): HasMany
    {
        return $this->hasMany(Quote::class);
    }

    /** @return HasMany<TransferSignature, $this> */
    public function signatures(): HasMany
    {
        return $this->hasMany(TransferSignature::class);
    }

    /** @return HasMany<Deposit, $this> */
    public function deposits(): HasMany
    {
        return $this->hasMany(Deposit::class);
    }

    /** @return HasMany<Review, $this> */
    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    /** @return HasMany<Charge, $this> */
    public function charges(): HasMany
    {
        return $this->hasMany(Charge::class);
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return HasMany<Lead, $this> */
    public function leads(): HasMany
    {
        return $this->hasMany(Lead::class);
    }

    /** @return HasMany<RecordDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(RecordDocument::class);
    }

    /** @return BelongsTo<Property, $this> */
    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
