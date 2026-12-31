<?php

declare(strict_types=1);

namespace App\Casafari\Models;

use App\Models\User;
use App\Valuations\Municipalities;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A home its owner advertises. Not a client: it never becomes a contact of the panel on its own. The owner's name,
 * phone and email are encrypted and the row is deleted on borrar_en (12 months, CASAFARI's terms).
 *
 * @property int $team_id
 * @property string $psl_id
 * @property ?string $telefono
 * @property ?string $email
 * @property ?Carbon $informado_en
 * @property ?Carbon $volver_en the day to call again
 * @property ?string $motivo one of REASONS
 * @property ?string $ciudad the town; null until it is known (searches of a comarca or a province)
 * @property ?string $ine its municipality in the INE's list; empty when it is not known where it is
 * @property ?string $cp postcode
 * @property ?float $precio
 * @property ?float $precio_antes
 * @property ?Carbon $retirado_en
 * @property ?string $senales «,traspaso,local,», of SIGNALS
 * @property ?int $duplicado_de the advert this one repeats
 * @property ?string $lugar the neighbourhood or village inside it; empty when there is nothing smaller to say
 */
final class Lead extends Model
{
    public const STATES = ['nuevo', 'no_contesta', 'contactado', 'cita', 'captado', 'descartado'];

    /** Someone spoke to the owner. */
    public const TALKED = ['contactado', 'cita', 'captado'];

    /** The states that may have a day to call again. */
    public const OPEN = ['no_contesta', 'contactado'];

    /** Why it was discarded. */
    public const REASONS = ['zona', 'no_quiere', 'vendido', 'agencia', 'precio', 'no_encaja', 'otro'];

    /** Of those, the ones that count everywhere: the owner said no, there is nothing to sell or it is not theirs. The rest only tidy up the list of calls. */
    private const FINAL = ['no_quiere', 'vendido', 'agencia'];

    /** What its type and title say, for whoever looks for investments: rules anyone can read, no guessing. */
    public const SIGNALS = ['traspaso', 'local', 'suelo', 'inversion'];

    private const COMMERCIAL = ['retail', 'office', 'other_commercial', 'warehouse', 'industrial', 'building', 'restaurant', 'hotel', 'storage', 'commercial'];

    private const LAND = ['plot', 'land', 'terrain', 'rustic', 'urban_plot'];

    protected $table = 'clarto_casafari_leads';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['precio_antes' => 'float', 'precio_en' => 'date', 'retirado_en' => 'date', 'nombre' => 'encrypted', 'telefono' => 'encrypted', 'email' => 'encrypted', 'precio' => 'float', 'superficie' => 'float',
            'visto_en' => 'date', 'contactado_en' => 'datetime', 'informado_en' => 'datetime', 'volver_en' => 'date', 'borrar_en' => 'date'];
    }

    public static function signals(?string $type, ?string $title): ?string
    {
        $title = mb_strtolower((string) $title);
        $home = ! in_array($type, [null, '', 'other', 'otro', ...self::COMMERCIAL, ...self::LAND], true);
        $found = array_keys(array_filter([
            'traspaso' => preg_match('/\btraspas[oa]/u', $title) === 1,
            'local' => in_array($type, self::COMMERCIAL, true) || (! $home && preg_match('/\b(local|oficina|nave|despacho)\b/u', $title) === 1),
            'suelo' => in_array($type, self::LAND, true) || (! $home && preg_match('/\b(solar|parcela|terreno)\b/u', $title) === 1),
            'inversion' => preg_match('/\binver(sión|sion|sores|sor)\b|rentabilidad|nuda propiedad|\b(con|tiene) inquilin|\bpara reformar\b|\ba reformar\b/u', $title) === 1,
        ]));

        return $found === [] ? null : ','.implode(',', $found).',';
    }

    /** Nobody else has to write to them either. */
    public function closed(): bool
    {
        return $this->estado === 'captado' || ($this->estado === 'descartado' && in_array($this->motivo, self::FINAL, true));
    }

    /**
     * Those of the areas in use, those whose municipality is not known yet and whoever somebody has already dealt with,
     * wherever it is; or the others. While there is no area in use, nothing is left out.
     *
     * @param  Builder<self>  $query
     */
    public function scopeInCoverage(Builder $query, int|string|null $teamId, bool $inside = true): void
    {
        $towns = Area::covered($teamId);
        $ours = fn (Builder $q): Builder => $q->whereIn('ine', $towns)->orWhereNull('ine')->orWhere('ine', '')->orWhere('estado', '!=', 'nuevo');
        match (true) {
            $towns === [] => $inside ? $query : $query->whereRaw('1 = 0'),
            $inside => $query->where($ours),
            default => $query->whereNot($ours),
        };
    }

    /** The town, else the place it was searched in when that is one. A comarca or a province does not say where it is. */
    public function place(): ?string
    {
        $zone = $this->zone;

        return $this->ciudad ?? ($zone?->ine === null || Municipalities::name($zone->ine) !== null ? $zone?->nombre : null);
    }

    /** The portal as people know it: CASAFARI says «Fotocasa for Sale» or «Milanuncios FSBO». */
    public static function portalName(?string $portal): ?string
    {
        return $portal === null ? null : preg_replace(['/\s+(for\s+(sale|rent)|FSBO)$/i', '/^Pisos$/i'], ['', 'Pisos.com'], $portal);
    }

    /** «Ver en Idealista» */
    public function seeIt(): string
    {
        return filled($this->portal) ? __('casafari.particulares.ver_en', ['portal' => self::portalName($this->portal)]) : __('casafari.particulares.ver');
    }

    /** «Puerto de Sagunto · San José» */
    public function exactPlace(): string
    {
        return implode(' · ', array_filter([$this->place(), $this->lugar]));
    }

    /** @return BelongsTo<User, $this> */
    public function asignado(): BelongsTo
    {
        return $this->belongsTo(User::class, 'asignado_id');
    }

    /** @return BelongsTo<Zone, $this> */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    /** @return BelongsTo<Daily, $this> the morning that brought it */
    public function daily(): BelongsTo
    {
        return $this->belongsTo(Daily::class);
    }
}
