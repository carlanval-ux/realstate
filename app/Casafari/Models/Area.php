<?php

declare(strict_types=1);

namespace App\Casafari\Models;

use App\Casafari\Territory;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * One of our commercial areas: a name, its municipalities and who carries it. It has nothing to do with what CASAFARI is
 * asked, and changing them costs nothing. A municipality is in one area at most, and what is in none of those in use is
 * not worked: neither in the list of calls nor in the automated capture.
 *
 * @property int $team_id
 * @property string $nombre
 * @property list<string> $municipios INE codes
 * @property ?int $responsable_id
 * @property bool $activa false: prepared for later
 */
final class Area extends Model
{
    protected $table = 'clarto_casafari_areas';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['municipios' => 'array', 'activa' => 'boolean'];
    }

    public static function createDefaults(int $teamId): void
    {
        if (self::query()->where('team_id', $teamId)->exists()) {
            return;
        }
        DB::transaction(function () use ($teamId): void {
            foreach (Territory::defaultAreas() as $name => [$towns, $active]) {
                self::query()->create(['team_id' => $teamId, 'nombre' => $name, 'municipios' => $towns, 'activa' => $active]);
            }
        });
    }

    /**
     * The municipalities worked now.
     *
     * @param  list<int>  $only  of these areas; none means all of them
     * @return list<string> INE codes
     */
    public static function covered(int|string|null $teamId, array $only = []): array
    {
        return self::query()->where('team_id', $teamId)->where('activa', true)->when($only !== [], fn ($q) => $q->whereKey($only))->get()
            ->pluck('municipios')->flatten()->map(strval(...))->unique()->values()->all();
    }

    /**
     * Writes an area down. The municipalities it takes leave the area they were in, and the adverts there that nobody has
     * called yet go from who carried that one to who carries this one.
     *
     * @param  array<string, mixed>  $data
     */
    public static function keep(self $area, array $data): void
    {
        DB::transaction(function () use ($area, $data): void {
            $area->fill($data)->save();
            foreach (self::query()->where('team_id', $area->team_id)->whereKeyNot($area->getKey())->lockForUpdate()->get() as $other) {
                $taken = array_values(array_intersect($other->municipios, $area->municipios));
                if ($taken === []) {
                    continue;
                }
                $other->forceFill(['municipios' => array_values(array_diff($other->municipios, $taken))])->save();
                if ($area->activa && $area->responsable_id !== null && $other->responsable_id !== null) {
                    Lead::query()->where('team_id', $area->team_id)->where('estado', 'nuevo')->where('asignado_id', $other->responsable_id)->whereIn('ine', $taken)
                        ->update(['asignado_id' => $area->responsable_id]);
                }
            }
        });
        self::assignLeads();
    }

    /** Adverts nobody carries yet go to whoever carries their area. */
    public static function assignLeads(): void
    {
        foreach (self::query()->where('activa', true)->whereNotNull('responsable_id')->orderBy('id')->get() as $area) {
            Lead::query()->where('team_id', $area->team_id)->where('estado', 'nuevo')->whereNull('asignado_id')->whereIn('ine', $area->municipios)
                ->update(['asignado_id' => $area->responsable_id]);
        }
    }

    /** @return BelongsTo<User, $this> */
    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }
}
