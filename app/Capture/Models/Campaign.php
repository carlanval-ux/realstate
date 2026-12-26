<?php

declare(strict_types=1);

namespace App\Capture\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Who is written to, where, in which language and at what hours. Its texts are its own or the library's (Text).
 *
 * @property string $nombre
 * @property string $estado one of STATES
 * @property list<string> $perfiles
 * @property ?list<int> $zonas commercial areas; none means all of the module's
 * @property list<int> $dias
 * @property list<array{desde: string, hasta: string}> $ventanas
 * @property ?int $seguimiento_dias working days until the only follow-up; null for none
 */
final class Campaign extends Model
{
    public const STATES = ['borrador', 'activa', 'pausada', 'archivada'];

    protected $table = 'clarto_captacion_campaigns';

    protected $guarded = ['id'];

    protected $attributes = ['estado' => 'borrador', 'idioma' => 'es'];

    protected function casts(): array
    {
        return ['perfiles' => 'array', 'zonas' => 'array', 'dias' => 'array', 'ventanas' => 'array', 'activada_en' => 'datetime', 'seguimiento_dias' => 'integer'];
    }

    /** @return HasMany<Text, $this> */
    public function texts(): HasMany
    {
        return $this->hasMany(Text::class);
    }

    /** @return HasMany<Message, $this> */
    public function messages(): HasMany
    {
        return $this->hasMany(Message::class);
    }

    /** @return BelongsTo<User, $this> */
    public function activadaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activada_por');
    }
}
