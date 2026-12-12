<?php

declare(strict_types=1);

namespace App\Valuations;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * «Valoración manual» (propuesta de valoración ajustada a mercado): the team's survey of a property, the AI proposal and
 * the auditor's final figures. It is a valuation, never an appraisal (tasación). It may come from an automatic request
 * (source_request_id), which it copies and never modifies. Same visibility as the automatic ones (ValuationAccess).
 */
final class MarketValuation extends Model
{
    public const STATUSES = ['peritaje' => 'Peritaje', 'propuesta' => 'Propuesta de la IA', 'cerrada' => 'Cerrada'];

    protected $table = 'clarto_market_valuations';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'property' => 'array', 'catastro' => 'array', 'survey' => 'array', 'owners' => 'array', 'finances' => 'array',
            'baseline' => 'array', 'ai_proposal' => 'array', 'final' => 'array', 'historial' => 'array',
            'ai_at' => 'datetime', 'closed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::created(function (self $valuation): void {
            if ($valuation->reference === null) {
                $valuation->forceFill(['reference' => sprintf('VM-%06d', $valuation->getKey())])->saveQuietly();
            }
        });
    }

    /** @return BelongsTo<ValuationRequest, $this> */
    public function sourceRequest(): BelongsTo
    {
        return $this->belongsTo(ValuationRequest::class, 'source_request_id');
    }

    /** @return BelongsTo<User, $this> */
    public function auditor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'auditor_id');
    }

    /** @param Builder<self> $query */
    public function scopeVisibleTo(Builder $query, ?object $user): Builder
    {
        if ($user === null) {
            return $query->whereRaw('1 = 0');
        }
        if (method_exists($user, 'isSuperAdmin') && $user->isSuperAdmin()) {
            return $query;
        }
        $teams = collect(method_exists($user, 'allTeams') ? $user->allTeams() : [])->map->getKey()
            ->filter(fn ($teamId): bool => ValuationAccess::allows($user, $teamId))->values()->all();

        return $query->whereIn('team_id', $teams);
    }

    public function canBeManagedBy(?object $user): bool
    {
        return ValuationAccess::allows($user, $this->team_id, ValuationAccess::MANAGE);
    }

    /**
     * «Pasar a valoración manual»: a new manual valuation with what the automatic request already holds (address, INE
     * municipality, Catastro, surfaces, rooms…) and its current result as baseline. The automatic request is only read:
     * no run, no GHL, no delivery, no notice. Asking twice returns the open one instead of a duplicate.
     */
    public static function fromAutomatic(ValuationRequest $request, ?int $userId): self
    {
        $open = self::query()->where('source_request_id', $request->getKey())->where('status', '!=', 'cerrada')->latest('id')->first();
        if ($open !== null) {
            return $open;
        }
        $p = (array) $request->property;
        $result = (array) ($request->currentRun?->result ?? []);

        return DB::transaction(fn (): self => self::query()->create([
            'team_id' => $request->team_id,
            'source_request_id' => $request->getKey(),
            'status' => 'peritaje',
            'operation' => (string) ($request->operation ?? 'venta'),
            'property' => [...$p, 'direccion_confirmada' => $request->address(), 'municipio' => $request->municipality() ?: ($p['municipio'] ?? null),
                'municipio_ine' => $request->catastro['municipio_ine'] ?? $p['municipio_ine'] ?? null,
                'codigo_postal' => $p['codigo_postal'] ?? $request->catastro['codigo_postal'] ?? null,
                'rc' => $request->catastro['rc'] ?? $p['rc'] ?? null],
            'catastro' => $request->catastro,
            // The survey starts with what the client already told the website (rooms, extras), for the team to confirm.
            'survey' => array_filter([
                'superficie_util_m2' => $p['superficie_util_m2'] ?? null,
                'superficie_construida_m2' => $p['superficie_construida_m2'] ?? null,   // Catastro's surface stays in catastro (it already includes common areas)
                'terraza_m2' => $p['terraza_m2'] ?? null,
                'ano_construccion' => $request->catastro['ano_construccion'] ?? $p['ano_construccion'] ?? null,
                'ascensor' => isset($p['ascensor']) ? ((bool) $p['ascensor'] ? 'si' : 'no') : null,
                'garaje' => filled($p['garaje'] ?? null) && $p['garaje'] !== 'no' ? true : null,
                'trastero' => isset($p['trastero']) ? ((bool) $p['trastero'] ? 'si' : 'no') : null,
                'conservacion' => $p['conservacion'] ?? null,
                'exterior' => isset($p['exterior']) ? (bool) $p['exterior'] : null,
            ], fn ($v): bool => $v !== null),
            'owners' => array_filter(['titular_1_nombre' => $request->contact['nombre'] ?? null]),
            'baseline' => ($result['estado'] ?? null) === 'estimada' ? $result : null,
            'created_by' => $userId,
            'auditor_id' => $userId,
        ]));
    }

    public function address(): string
    {
        return (string) ($this->property['direccion_confirmada'] ?? $this->catastro['direccion'] ?? '—');
    }

    public function municipality(): string
    {
        return Municipalities::label($this->catastro['municipio'] ?? $this->property['municipio'] ?? '', $this->catastro['municipio_ine'] ?? $this->property['municipio_ine'] ?? null);
    }

    /**
     * The estimator's subject from the survey (same keys as ValuationEngine::subject), for the baseline and the AI.
     *
     * @return array<string, mixed>
     */
    public function subject(): array
    {
        $s = (array) $this->survey;
        $request = new ValuationRequest([
            'property' => [...(array) $this->property,
                'superficie_util_m2' => $s['superficie_util_m2'] ?? null,
                'superficie_construida_m2' => $s['superficie_construida_m2'] ?? null,
                'terraza_m2' => $s['terraza_m2'] ?? null,
                'planta' => $this->property['planta'] ?? null,
                'ascensor' => isset($s['ascensor']) ? in_array($s['ascensor'], ['si', 'dos'], true) : null,
                'exterior' => $s['exterior'] ?? null,
                'garaje' => ($s['garaje'] ?? false) ? 'incluido' : null,
                'trastero' => isset($s['trastero']) ? $s['trastero'] === 'si' : null,
                'conservacion' => $s['conservacion'] ?? null,
                'ano_construccion' => $s['ano_construccion'] ?? null,
                'dormitorios' => self::bedrooms($s) ?: null,
                'banos' => self::bathrooms($s) ?: null,
            ],
            'catastro' => $this->catastro,
        ]);

        return app(ValuationEngine::class)->subject($request);
    }

    /** @param array<string, mixed> $s */
    public static function bedrooms(array $s): int
    {
        return (int) collect(['dorm_dobles_ext', 'dorm_dobles_int', 'dorm_ind_ext', 'dorm_ind_int'])->sum(fn (string $k): int => (int) ($s[$k] ?? 0));
    }

    /** @param array<string, mixed> $s */
    public static function bathrooms(array $s): int
    {
        return (int) collect(['banos_ext', 'banos_int'])->sum(fn (string $k): int => (int) ($s[$k] ?? 0));
    }

    /** Auditor's field (final) => [label, the AI proposal's key] for the change log and the comparison. */
    public const FINAL_FIELDS = [
        'precio' => ['Precio final', 'valor_recomendado'], 'minimo' => ['Horquilla mínima', 'horquilla.min'], 'maximo' => ['Horquilla máxima', 'horquilla.max'],
        'eur_m2_base' => ['€/m² de partida', 'eur_m2_partida'], 'superficie_m2' => ['Superficie de cálculo', 'superficie_base_m2'],
        'ajustes' => ['Ajustes', 'ajustes'], 'confianza' => ['Confianza', 'confianza'], 'resumen' => ['Resumen para el cliente', 'resumen'],
    ];

    /** The AI's figures as the auditor's starting point (same keys as final). @return array<string, mixed> */
    public static function finalFromProposal(array $p): array
    {
        return [
            'precio' => $p['valor_recomendado'] ?? null, 'minimo' => $p['horquilla']['min'] ?? null, 'maximo' => $p['horquilla']['max'] ?? null,
            'eur_m2_base' => $p['eur_m2_partida'] ?? null, 'superficie_m2' => $p['superficie_base_m2'] ?? null, 'eur_m2' => $p['eur_m2'] ?? null,
            'ajustes' => array_map(fn (array $a): array => array_intersect_key($a, array_flip(['caracteristica', 'porcentaje', 'importe', 'justificacion'])), (array) ($p['ajustes'] ?? [])),
            'confianza' => $p['confianza'] ?? null, 'resumen' => $p['resumen'] ?? null,
        ];
    }

    /**
     * Records each figure the auditor changed, with what the AI had proposed for it (the trail the owner asked for:
     * who changed what, AI versus final).
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     */
    public function recordChanges(array $before, array $after, ?User $user): void
    {
        $proposal = (array) $this->ai_proposal;
        $log = (array) $this->historial;
        $norm = fn (mixed $v): string => (string) json_encode(is_numeric($v) ? (float) $v : ($v === [] || $v === '' ? null : $v));   // an empty repeater is not a change
        foreach (self::FINAL_FIELDS as $field => [$label, $aiKey]) {
            if ($norm($before[$field] ?? null) === $norm($after[$field] ?? null)) {
                continue;
            }
            $log[] = [
                'fecha' => now()->toIso8601String(), 'user_id' => $user?->getKey(), 'usuario' => $user?->name,
                'campo' => $field, 'etiqueta' => $label, 'ia' => data_get($proposal, $aiKey), 'antes' => $before[$field] ?? null, 'despues' => $after[$field] ?? null,
            ];
        }
        $this->historial = $log;
    }
}
