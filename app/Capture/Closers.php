<?php

declare(strict_types=1);

namespace App\Capture;

use App\Acquisition\NurturePlan;
use App\Capture\Models\Closer;
use App\Capture\Models\Event;
use App\Capture\Models\Opportunity;
use App\Capture\Models\Settings;
use App\Casafari\Models\Area;
use Illuminate\Support\Collection;
use Liberu\Foundation\Organizations\Models\Team;

/** Who closes what: the main person of the area with the least on their hands; when none can, the substitute. */
final class Closers
{
    private const OPEN = ['pendiente_permiso', 'autorizado', 'contactado', 'conversacion', 'cualificado', 'cita', 'cita_cancelada', 'negociacion'];

    /** Gives every eligible one without anybody to whoever carries its area. From there on it waits for the permission. */
    public static function share(Settings $settings): int
    {
        $given = 0;
        $waiting = fn () => Opportunity::query()->where('team_id', $settings->team_id)->where('estado', 'elegible');
        // Town by town: one where nobody is free does not leave the others waiting.
        foreach ($waiting()->distinct()->pluck('ine') as $ine) {
            foreach ($waiting()->where('ine', $ine)->orderByRaw('responsable_id is null')->orderBy('id')->limit(100)->get() as $on) {
                if (! self::assign($on)) {
                    break;
                }
                $given++;
            }
        }

        return $given;
    }

    public static function assign(Opportunity $on, ?int $userId = null): bool
    {
        $userId ??= $on->responsable_id ?? self::pick($on)?->user_id;
        if ($userId === null) {
            return false;
        }
        if ($on->responsable_id !== $userId) {
            $on->forceFill(['responsable_id' => $userId])->save();
            $on->unsetRelation('responsable');
            Event::log($on->team_id, 'asignado', $on->responsable?->name, $on);
            Notices::about($on, __('captacion.avisos.asignada'));
        }
        if ($on->estado === 'elegible') {
            Funnel::move($on, 'pendiente_permiso', 'asignada');
        }

        return true;
    }

    public static function pick(Opportunity $on): ?Closer
    {
        $areas = $on->ine === null ? [] : Area::query()->where('team_id', $on->team_id)->where('activa', true)->get()->filter(fn (Area $area): bool => in_array($on->ine, $area->municipios, true))->modelKeys();
        $free = Closer::query()->where('team_id', $on->team_id)->where('activo', true)->whereIn('user_id', Team::query()->find($on->team_id)?->allUsers()->modelKeys() ?? [])
            ->where(fn ($q) => $q->whereNull('ausente_hasta')->orWhereDate('ausente_hasta', '<', NurturePlan::today()->toDateString()))->get()
            ->filter(fn (Closer $closer): bool => blank($closer->zonas) || array_intersect($closer->zonas, $areas) !== []);
        $load = Opportunity::query()->where('team_id', $on->team_id)->whereIn('estado', self::OPEN)->whereIn('responsable_id', $free->pluck('user_id'))->selectRaw('responsable_id, count(*) as n')->groupBy('responsable_id')->pluck('n', 'responsable_id');
        $free = $free->filter(fn (Closer $closer): bool => (int) ($load[$closer->user_id] ?? 0) < $closer->capacidad);
        $least = fn (Collection $some): ?Closer => $some->sortBy(fn (Closer $closer): array => [(int) ($load[$closer->user_id] ?? 0), $closer->getKey()])->first();

        return $least($free->where('papel', 'principal')) ?? $least($free->where('papel', 'suplente'));
    }
}
