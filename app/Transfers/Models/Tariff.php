<?php

declare(strict_types=1);

namespace App\Transfers\Models;

use App\Models\User;
use App\Transfers\Fees\TariffRules;
use App\Transfers\TransferException;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One version of a company's fee schedule. Only a draft can be edited or deleted: once approved it stays as it was, who
 * approved it and from when included, and a change is the next version (newVersion()).
 *
 * @property int $team_id
 * @property int $version
 * @property string $estado one of STATES
 * @property ?Carbon $vigente_desde
 * @property array<string, mixed> $valores App\Transfers\Fees\TariffRules says what is in it
 * @property ?int $anterior_id the version it was copied from
 * @property ?int $creado_por
 * @property ?int $aprobado_por
 * @property ?Carbon $aprobado_at
 */
final class Tariff extends Model
{
    public const STATES = ['borrador', 'aprobada', 'retirada'];

    protected $table = 'clarto_transfer_tariffs';

    protected $guarded = ['id'];

    protected $attributes = ['estado' => 'borrador'];

    protected function casts(): array
    {
        return ['valores' => 'array', 'vigente_desde' => 'date', 'aprobado_at' => 'datetime', 'version' => 'integer'];
    }

    protected static function booted(): void
    {
        self::creating(function (self $tariff): void {
            if ($tariff->getAttribute('version') === null) {
                $tariff->version = (int) self::query()->where('team_id', $tariff->team_id)->max('version') + 1;
            }
        });
        self::updating(function (self $tariff): void {
            $retiring = $tariff->getOriginal('estado') === 'aprobada' && $tariff->estado === 'retirada'
                && array_diff(array_keys($tariff->getDirty()), ['estado', 'updated_at']) === [];
            if ($tariff->getOriginal('estado') !== 'borrador' && ! $retiring) {
                throw new TransferException('tarifa_bloqueada');
            }
        });
        self::deleting(function (self $tariff): void {
            if ($tariff->getOriginal('estado') !== 'borrador') {
                throw new TransferException('tarifa_bloqueada');
            }
        });
    }

    /** The one in force today: approved, already started and, of those, the latest to start. */
    public static function current(int $teamId): ?self
    {
        return self::query()->where('team_id', $teamId)->where('estado', 'aprobada')
            ->whereDate('vigente_desde', '<=', now('Europe/Madrid')->toDateString())
            ->orderByDesc('vigente_desde')->orderByDesc('version')->first();
    }

    /** A draft copy with the next number. This version is left as it is. */
    public function newVersion(User $by): self
    {
        $copy = $this->replicate(['version', 'vigente_desde', 'aprobado_por', 'aprobado_at']);
        $copy->forceFill(['estado' => 'borrador', 'anterior_id' => $this->getKey(), 'creado_por' => $by->getKey()])->save();

        return $copy;
    }

    /** @throws TransferException when it is not a draft or its values do not hold together */
    public function approve(User $by, CarbonInterface $from): void
    {
        if ($this->estado !== 'borrador') {
            throw new TransferException('tarifa_bloqueada');
        }
        $problems = TariffRules::problems($this->valores);
        if ($problems !== []) {
            throw new TransferException('tarifa_invalida', ['problemas' => implode(' ', $problems)]);
        }
        $this->forceFill(['estado' => 'aprobada', 'vigente_desde' => $from->toDateString(), 'aprobado_por' => $by->getKey(), 'aprobado_at' => now()])->save();
    }

    /** @return BelongsTo<self, $this> */
    public function anterior(): BelongsTo
    {
        return $this->belongsTo(self::class, 'anterior_id');
    }

    /** @return BelongsTo<User, $this> */
    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    /** @return BelongsTo<User, $this> */
    public function aprobadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'aprobado_por');
    }
}
