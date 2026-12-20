<?php

declare(strict_types=1);

namespace App\Intelligence\Studies;

use App\Intelligence\Data\Models\Study;
use App\Intelligence\Data\Models\StudyItem;
use App\Intelligence\IntelligenceAccess;
use App\Models\User;
use App\Modules\ClartoModules;
use DomainException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * One flow for the three kinds of study (#193, docs/clarto/inteligencia-inmobiliaria.md §5, §9, D3):
 *
 *   borrador → calculando → para_revisar → validado → compartido, plus error and datos_insuficientes.
 *
 * - Creating, editing and calculating need «inteligencia.crear»; calculating runs in the queue (RunStudy).
 * - Validating needs «inteligencia.validar» and a study waiting for review. A validated or shared study never changes:
 *   «Nueva versión» copies it (definition and comparables) and keeps the old one (pattern of ValuationRun). The guard()
 *   below refuses any other write to it, whoever tries.
 * - Sharing needs «inteligencia.compartir» and a validated study without simulated data.
 * - Including or excluding comparables needs «inteligencia.comparables»; whoever cannot validate (the comercial) may
 *   only do it in the studies they created («propios», §10).
 * - Every change is in the study's history (StudyChange): who, what, before and after.
 */
final class StudyFlow
{
    /** States in which a study is closed: only a new version changes it. */
    public const LOCKED = ['validado', 'compartido'];

    /** States in which the definition may be edited and the study calculated. */
    public const EDITABLE = ['borrador', 'para_revisar', 'error', 'datos_insuficientes'];

    /**
     * A new study, started from a property file (its data already filled in) or from scratch.
     *
     * @param  array<string, mixed>  $definition  merged over what the file gives
     */
    public static function start(string $type, int|string $teamId, User $user, ?Property $property = null, array $definition = []): Study
    {
        ClartoModules::ensureEnabled(IntelligenceAccess::MODULE);
        self::authorize($user, $teamId, IntelligenceAccess::CREATE);
        if ($property !== null && (string) $property->team_id !== (string) $teamId) {
            throw new AuthorizationException(__('inteligencia_pantallas.flujo.otro_equipo'));
        }
        $base = $property !== null ? PropertySubject::definition($property) : ['operacion' => 'venta', 'ambito' => 'municipio', 'zona' => ['radio_m' => MarketArea::DEFAULT_RADIUS, 'poligono' => []], 'filtros' => [], 'sujeto' => []];
        $definition = array_replace_recursive($base, $definition);
        if ($type === 'inversion' && ! isset($definition['inversion'])) {
            $definition['inversion'] = InvestmentInputs::prefill((array) ($definition['sujeto'] ?? []));
        }

        return DB::transaction(function () use ($type, $teamId, $user, $property, $definition): Study {
            $study = Study::query()->create([
                'team_id' => $teamId, 'tipo' => $type, 'estado' => 'borrador', 'version' => 1,
                'titulo' => $property !== null ? PropertySubject::title($type, $property) : __('inteligencia.tipos.'.$type),
                'property_id' => $property?->getKey(), 'definicion' => $definition, 'created_by' => $user->getKey(),
            ]);
            StudyChange::log($study, 'creado', null, null, ['tipo' => $type, 'inmueble' => $property?->getKey()], $user->getKey());

            return $study;
        });
    }

    /**
     * Saves the title and definition, logging every field that changed. A study already calculated goes back to
     * «borrador»: its results no longer match the definition.
     *
     * @param  array<string, mixed>  $definition
     */
    public static function update(Study $study, User $user, array $definition, ?string $title = null): Study
    {
        self::authorize($user, $study->team_id, IntelligenceAccess::CREATE);
        self::ensureEditable($study);
        $before = self::flatten((array) $study->definicion);
        $after = self::flatten($definition);

        return DB::transaction(function () use ($study, $user, $definition, $title, $before, $after): Study {
            foreach (array_unique([...array_keys($before), ...array_keys($after)]) as $field) {
                if (self::same($before[$field] ?? null, $after[$field] ?? null)) {
                    continue;
                }
                StudyChange::log($study, 'campo', $field, $before[$field] ?? null, $after[$field] ?? null, $user->getKey());
            }
            if ($title !== null && $title !== $study->titulo) {
                StudyChange::log($study, 'campo', 'titulo', $study->titulo, $title, $user->getKey());
                $study->titulo = $title;
            }
            $study->definicion = $definition;
            if ($study->isDirty('definicion') && $study->estado !== 'borrador') {
                self::moveTo($study, 'borrador', $user);
            }
            $study->save();

            return $study;
        });
    }

    /** «Calcular»: checks the definition, marks the study «calculando» and queues the calculation. */
    public static function calculate(Study $study, User $user): void
    {
        ClartoModules::ensureEnabled(IntelligenceAccess::MODULE);
        self::authorize($user, $study->team_id, IntelligenceAccess::CREATE);
        self::ensureEditable($study);
        if ($study->tipo !== 'inversion' && ($problem = MarketArea::problem((array) $study->definicion)) !== null) {
            throw new DomainException($problem);
        }
        self::moveTo($study, 'calculando', $user);
        $study->save();
        RunStudy::dispatch($study->getKey(), $user->getKey());
    }

    /** «Validar»: a professional with «inteligencia.validar» approves a study waiting for review. */
    public static function validate(Study $study, User $user): void
    {
        self::authorize($user, $study->team_id, IntelligenceAccess::VALIDATE);
        if ($study->estado !== 'para_revisar') {
            throw new DomainException(__('inteligencia_pantallas.flujo.solo_para_revisar'));
        }
        self::moveTo($study, 'validado', $user);
        // The validated figure, where the closings history (block 2, ValuationLinks::deviations) reads it.
        $value = data_get($study->resultado, 'valoracion.resultado.valor_redondeado');
        $study->forceFill(['validado_por' => $user->getKey(), 'validado_en' => now()]
            + (is_numeric($value) ? ['resultado' => [...(array) $study->resultado, 'valor' => $value]] : []))->save();
    }

    /**
     * «Compartido»: recorded when the study goes to a third party (documents and links, block 5, call this). Only a
     * validated study without simulated data.
     */
    public static function share(Study $study, User $user): void
    {
        self::authorize($user, $study->team_id, IntelligenceAccess::SHARE);
        if (! in_array($study->estado, self::LOCKED, true)) {
            throw new DomainException(__('inteligencia_pantallas.flujo.compartir_sin_validar'));
        }
        if ($study->simulado) {
            throw new DomainException(__('inteligencia_pantallas.flujo.compartir_simulado'));
        }
        if ($study->estado === 'validado') {
            self::moveTo($study, 'compartido', $user);
            $study->save();
        }
    }

    /** «Nueva versión»: copies a closed study (definition and comparables) as a draft; the old one stays as it was. */
    public static function newVersion(Study $study, User $user): Study
    {
        self::authorize($user, $study->team_id, IntelligenceAccess::CREATE);
        if (! in_array($study->estado, self::LOCKED, true)) {
            throw new DomainException(__('inteligencia_pantallas.flujo.version_solo_cerrado'));
        }
        if (Study::query()->where('parent_id', $study->getKey())->exists()) {
            throw new DomainException(__('inteligencia_pantallas.flujo.version_existe'));
        }

        return DB::transaction(function () use ($study, $user): Study {
            $copy = $study->replicate(['validado_por', 'validado_en', 'resultado', 'faltas']);
            $copy->forceFill(['estado' => 'borrador', 'version' => $study->version + 1, 'parent_id' => $study->getKey(), 'created_by' => $user->getKey(), 'simulado' => false])->save();
            foreach ($study->items()->get() as $item) {
                $copy->items()->create($item->only(['listing_id', 'transaction_id', 'incluido', 'motivo', 'puntuacion', 'ajustes', 'user_id']));
            }
            StudyChange::log($copy, 'version', 'version', $study->version, $copy->version, $user->getKey());

            return $copy;
        });
    }

    /** Includes or excludes a comparable of the study, with the reason. */
    public static function toggleComparable(StudyItem $item, User $user, bool $included, ?string $reason = null): void
    {
        $study = $item->study;
        if (! self::canManageComparables($study, $user)) {
            throw new AuthorizationException(__('inteligencia_pantallas.flujo.sin_permiso_comparables'));
        }
        self::ensureEditable($study);
        if (! $included && blank($reason)) {
            throw new DomainException(__('inteligencia_pantallas.flujo.motivo_exclusion'));
        }
        if ($included && $study->tipo === 'valoracion' && ($withheld = StudyCalculator::withheldFromValue($item)) !== null) {
            throw new DomainException($withheld);   // it would be dropped again at the next calculation
        }
        $before = ['incluido' => $item->incluido, 'motivo' => $item->motivo];
        $item->forceFill(['incluido' => $included, 'motivo' => $reason, 'user_id' => $user->getKey()])->save();
        StudyChange::log($study, 'comparable', 'comparable#'.($item->listing_id ? 'oferta-'.$item->listing_id : 'cierre-'.$item->transaction_id), $before, ['incluido' => $included, 'motivo' => $reason], $user->getKey());
        if ($study->estado !== 'borrador') {
            self::moveTo($study, 'borrador', $user);
            $study->save();
        }
    }

    public static function canManageComparables(Study $study, ?User $user): bool
    {
        return $user !== null && IntelligenceAccess::allows($user, $study->team_id, IntelligenceAccess::COMPARABLES)
            && (IntelligenceAccess::allows($user, $study->team_id, IntelligenceAccess::VALIDATE) || (string) $study->created_by === (string) $user->getKey());
    }

    public static function isLocked(Study $study): bool
    {
        return in_array($study->getOriginal('estado') ?? $study->estado, self::LOCKED, true);
    }

    /**
     * Nobody writes a closed study or its comparables (registered from ClartoIntelligenceServiceProvider::boot()).
     * Allowed on a closed study: validado → compartido, and nothing else.
     */
    public static function guard(): void
    {
        Study::updating(function (Study $study): void {
            if (! in_array($study->getOriginal('estado'), self::LOCKED, true)) {
                return;
            }
            $changed = array_diff(array_keys($study->getDirty()), ['estado', 'updated_at']);
            $sharing = $study->getOriginal('estado') === 'validado' && in_array($study->estado, self::LOCKED, true);
            if ($changed !== [] || ! ($sharing || ! $study->isDirty('estado'))) {
                throw new DomainException(__('inteligencia_pantallas.flujo.cerrado'));
            }
        });
        $refuse = function (StudyItem $item): void {
            $study = Study::query()->find($item->study_id);
            if ($study !== null && in_array($study->estado, self::LOCKED, true)) {
                throw new DomainException(__('inteligencia_pantallas.flujo.cerrado'));
            }
        };
        StudyItem::saving($refuse);
        StudyItem::deleting($refuse);
    }

    /** @throws AuthorizationException */
    public static function authorize(?User $user, int|string|null $teamId, string $permission): void
    {
        if (! IntelligenceAccess::allows($user, $teamId, $permission)) {
            throw new AuthorizationException(__('inteligencia_pantallas.flujo.sin_permiso', ['permiso' => __('inteligencia.permisos.'.$permission)]));
        }
    }

    /** Changes the state (not saved) and logs it. */
    public static function moveTo(Study $study, string $state, ?User $user, ?string $note = null): void
    {
        if ($study->estado === $state) {
            return;
        }
        StudyChange::log($study, 'estado', 'estado', $study->estado, $note !== null ? ['estado' => $state, 'nota' => $note] : $state, $user?->getKey());
        $study->estado = $state;
    }

    private static function ensureEditable(Study $study): void
    {
        if (in_array($study->estado, self::LOCKED, true)) {
            throw new DomainException(__('inteligencia_pantallas.flujo.cerrado'));
        }
        if ($study->estado === 'calculando') {
            throw new DomainException(__('inteligencia_pantallas.flujo.calculando'));
        }
    }

    /**
     * «zona.radio_m» => 500: nested keys as dots, lists (a polygon, the views) kept whole as one field.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function flatten(array $values, string $prefix = ''): array
    {
        $out = [];
        foreach ($values as $key => $value) {
            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                $out += self::flatten($value, $prefix.$key.'.');
            } else {
                $out[$prefix.$key] = $value;
            }
        }

        return $out;
    }

    private static function same(mixed $a, mixed $b): bool
    {
        $norm = fn (mixed $v): string => (string) json_encode(is_numeric($v) ? (float) $v : ($v === '' || $v === [] ? null : $v));

        return $norm($a) === $norm($b);
    }
}
