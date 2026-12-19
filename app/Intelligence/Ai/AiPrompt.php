<?php

declare(strict_types=1);

namespace App\Intelligence\Ai;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * One version of a flow's instructions (clarto_ai_prompts). Versions are never edited or deleted: saving creates the
 * next one and makes it the active one; going back copies an older version as a new one, so the history reads in
 * order. With nothing saved, the flow runs the code's default as version 0.
 *
 * @property string $flujo
 * @property int $version
 * @property string $instrucciones
 * @property string|null $modelo
 * @property string|null $nota
 * @property bool $activa
 * @property int|null $autor_id
 */
final class AiPrompt extends Model
{
    protected $table = 'clarto_ai_prompts';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['activa' => 'boolean', 'version' => 'integer'];
    }

    /** The version that runs: the active saved one, else the code's default (unsaved, version 0). */
    public static function active(string $flow): self
    {
        return self::query()->where('flujo', $flow)->where('activa', true)->orderByDesc('version')->first()
            ?? self::fallback($flow);
    }

    /** The code's default instructions as an unsaved version 0. */
    public static function fallback(string $flow): self
    {
        return new self(['flujo' => $flow, 'version' => 0, 'instrucciones' => AiFlows::get($flow)['instrucciones'], 'modelo' => null, 'activa' => true]);
    }

    /** Saves the next version and makes it the active one. */
    public static function saveVersion(string $flow, string $instructions, ?string $model, ?string $note, int|string|null $authorId): self
    {
        AiFlows::get($flow);   // unknown flow → InvalidArgumentException
        $instructions = trim($instructions);
        if (mb_strlen($instructions) < 20) {
            throw new InvalidArgumentException('Las instrucciones están vacías o son demasiado cortas.');
        }

        return DB::transaction(function () use ($flow, $instructions, $model, $note, $authorId): self {
            $last = (int) self::query()->where('flujo', $flow)->lockForUpdate()->max('version');
            self::query()->where('flujo', $flow)->where('activa', true)->update(['activa' => false]);

            return self::query()->create([
                'flujo' => $flow, 'version' => $last + 1, 'instrucciones' => $instructions,
                'modelo' => filled($model) ? trim((string) $model) : null, 'nota' => filled($note) ? mb_strimwidth(trim((string) $note), 0, 250, '…') : null,
                'activa' => true, 'autor_id' => $authorId,
            ]);
        });
    }

    /** Going back: the chosen version (0 = the code's default) becomes the newest one. */
    public static function restore(string $flow, int $version, int|string|null $authorId): self
    {
        $old = $version === 0 ? self::fallback($flow) : self::query()->where('flujo', $flow)->where('version', $version)->firstOrFail();

        return self::saveVersion($flow, $old->instrucciones, $old->modelo, $version === 0 ? 'Vuelta a las instrucciones predeterminadas' : "Vuelta a la versión {$version}", $authorId);
    }
}
