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
 * asked: an advert is in every area that has its municipality, and changing them costs nothing.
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

    /** Adverts nobody carries yet go to whoever carries their area; the first area wins. */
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
