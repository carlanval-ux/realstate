<?php

declare(strict_types=1);

namespace App\Casafari\Models;

use App\Casafari\Spending;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An alert feed of CASAFARI: it tells the panel by itself, and every notice costs a token.
 *
 * @property int $team_id
 * @property ?int $feed_id CASAFARI's; null when it is stopped
 * @property string $nombre
 * @property string $operacion
 * @property list<int> $zonas
 * @property list<string> $eventos
 * @property int $tope tokens a month
 * @property int $recibidas
 * @property ?Carbon $ultima_en
 * @property ?string $parada_por
 */
final class Feed extends Model
{
    /** What CASAFARI may tell about. */
    public const EVENTS = ['new', 'price_down', 'price_up', 'reserved', 'delisted', 'sold'];

    protected $table = 'clarto_casafari_feeds';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['zonas' => 'array', 'eventos' => 'array', 'ultima_en' => 'datetime'];
    }

    /** @return list<int> the places a live alert follows: they cannot be removed */
    public static function placesInUse(int|string|null $teamId): array
    {
        return self::query()->where('team_id', $teamId)->whereNotNull('feed_id')->pluck('zonas')->flatten()->map(intval(...))->unique()->values()->all();
    }

    public function spentThisMonth(): int
    {
        return (int) Call::query()->where('feed_id', $this->getKey())->where('operacion', 'alerta')->where('created_at', '>=', Spending::start('mensual')->utc())->sum('tokens');
    }
}
