<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/** Queries, failures and cost per team, user, source and month (clarto_ii_usage), for the limits and the bill. */
final class Usage extends Model
{
    protected $table = 'clarto_ii_usage';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['consultas' => 'integer', 'fallos' => 'integer', 'coste' => 'float'];
    }

    public static function month(): string
    {
        return now()->format('Y-m');
    }

    public static function queriesThisMonth(int|string $teamId, int|string|null $userId, int $sourceId): int
    {
        return (int) self::query()->where(['team_id' => $teamId, 'user_id' => $userId, 'source_id' => $sourceId, 'mes' => self::month()])->value('consultas');
    }

    public static function record(int|string $teamId, int|string|null $userId, int $sourceId, int $queries = 1, float $cost = 0.0, int $failures = 0): void
    {
        DB::transaction(function () use ($teamId, $userId, $sourceId, $queries, $cost, $failures): void {
            $row = self::query()->firstOrCreate(['team_id' => $teamId, 'user_id' => $userId, 'source_id' => $sourceId, 'mes' => self::month()]);
            $row->forceFill(['consultas' => $row->consultas + $queries, 'fallos' => $row->fallos + $failures, 'coste' => $row->coste + $cost])->save();
        });
    }
}
