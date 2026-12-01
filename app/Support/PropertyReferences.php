<?php

declare(strict_types=1);

namespace App\Support;

use App\Collaborators\Collaborator;
use Illuminate\Support\Facades\DB;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * CLARTO property references (owner, 01/12/2026): «PR-2600001» for CLARTO's own portfolio, «CL1-2600001» for the
 * properties a collaborator brings (CL1, CL2… assigned once to each collaborator, like «VAL-000001» for valuations).
 * Stored on the property when it is created (real_estate_properties.clarto_reference) and never changed, so links,
 * portals and signed documents keep working. Unique across the whole panel and correlative per prefix: the counter row
 * is incremented inside a transaction (write lock until commit), so imports running at once never share a number; a
 * unique index is the last guard. A number is never reused (a deleted property leaves its number unused).
 */
final class PropertyReferences
{
    public const OWN = 'PR';

    public const COLLABORATOR = 'CL';

    /** «PR-2600001», «CL3-2600017». */
    public const PATTERN = '/^([A-Z]{2,3}\d{0,4})-(\d{6,})$/i';

    /** The previous, computed format «RE-2026-00042» (still accepted). */
    public const LEGACY_PATTERN = '/^[A-Za-z]+-\d{4}-0*(\d+)$/';

    /** Wiring (ClartoServiceProvider::boot): every property gets its reference when created; reference() reads it. */
    public static function register(): void
    {
        Property::$referenceUsing = static fn (Property $p): string => (string) ($p->getAttribute('clarto_reference') ?: self::legacy($p));
        Property::creating(static function (Property $p): void {
            if (blank($p->getAttribute('clarto_reference'))) {
                $p->setAttribute('clarto_reference', self::next(self::OWN));
            }
        });
        Property::replicating(static fn (Property $copy) => $copy->setAttribute('clarto_reference', null));   // a copy is a new property
    }

    /** Next reference of a collaborator's property: «CL1-2600001». */
    public static function forCollaborator(Collaborator $collaborator): string
    {
        return self::next($collaborator->referenceCode());
    }

    /** A collaborator's code, assigned once: «CL1», «CL2»… */
    public static function nextCollaboratorCode(): string
    {
        return self::COLLABORATOR.self::counter(self::COLLABORATOR);
    }

    /**
     * «PR-2600001»: the current year (26) and a correlative of 5 digits per prefix that never restarts (owner,
     * 01/12/2026: the year in front so «000001» does not read as our first property; in 2027 only the year changes,
     * «PR-2600153» → «PR-2700154»).
     */
    public static function next(string $prefix): string
    {
        return sprintf('%s-%s%05d', $prefix, now('Europe/Madrid')->format('y'), self::counter($prefix));
    }

    /** The previous, computed format («RE-2026-00042»): old links and messages keep finding the property. */
    public static function legacy(Property $p): string
    {
        return sprintf('%s-%d-%05d', config('app.property_reference_prefix', 'RE'), $p->created_at?->year ?? now()->year, $p->getKey());
    }

    /** True when the text is a CLARTO reference, current or previous format. */
    public static function looksLike(string $text): bool
    {
        return (bool) (preg_match(self::PATTERN, $text) || preg_match(self::LEGACY_PATTERN, $text));
    }

    /**
     * Narrows a property query to a reference: the stored one, or the previous format (by id; the caller checks it
     * against legacy() when it matters).
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Property>  $query
     * @return \Illuminate\Database\Eloquent\Builder<Property>
     */
    public static function whereReference($query, string $reference)
    {
        if (preg_match(self::LEGACY_PATTERN, $reference, $m)) {
            return $query->whereKey((int) $m[1]);
        }

        return $query->where($query->qualifyColumn('clarto_reference'), strtoupper($reference));
    }

    private static function counter(string $prefix): int
    {
        return DB::transaction(function () use ($prefix): int {
            DB::table('clarto_reference_counters')->insertOrIgnore(['prefix' => $prefix, 'last' => 0]);
            $row = DB::table('clarto_reference_counters')->where('prefix', $prefix);
            (clone $row)->increment('last');

            return (int) (clone $row)->value('last');
        });
    }
}
