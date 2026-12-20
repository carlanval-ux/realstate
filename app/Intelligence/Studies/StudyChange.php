<?php

declare(strict_types=1);

namespace App\Intelligence\Studies;

use App\Intelligence\Data\Models\Study;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * One line of a study's history (clarto_ii_study_changes): who, what, before and after. Never edited.
 *
 * @property array<string, mixed>|null $antes
 * @property array<string, mixed>|null $despues
 * @property Carbon|null $created_at
 */
final class StudyChange extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'clarto_ii_study_changes';

    protected $guarded = ['id'];

    protected static function booted(): void
    {
        self::updating(fn (): never => throw new LogicException('The history of a study is never edited.'));
    }

    protected function casts(): array
    {
        return ['antes' => 'array', 'despues' => 'array', 'created_at' => 'datetime'];
    }

    public static function log(Study $study, string $action, ?string $field = null, mixed $before = null, mixed $after = null, ?int $userId = null): self
    {
        return self::query()->create([
            'team_id' => $study->team_id, 'study_id' => $study->getKey(), 'user_id' => $userId ?? auth()->id(),
            'accion' => $action, 'campo' => $field, 'antes' => self::wrap($before), 'despues' => self::wrap($after),
        ]);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** JSON columns keep scalars too: wrapped as {"v": …}. */
    private static function wrap(mixed $value): ?array
    {
        return $value === null ? null : (is_array($value) ? $value : ['v' => $value]);
    }

    public static function show(?array $value): string
    {
        if ($value === null) {
            return '—';
        }
        $value = array_key_exists('v', $value) && count($value) === 1 ? $value['v'] : $value;

        return is_array($value) ? (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : (is_bool($value) ? ($value ? '✓' : '✗') : (string) $value);
    }
}
