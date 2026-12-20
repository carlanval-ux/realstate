<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Dedup;

use Illuminate\Database\Eloquent\Model;

/**
 * One pair of records that may be the same property or sale, for one team (clarto_ii_duplicates). `registro_a` is the
 * smaller key of the pair. See PropertyLinks.
 *
 * @property string $registro_a
 * @property string $registro_b
 * @property string $estado
 * @property string $origen
 * @property int $puntuacion
 * @property list<array{criterio: string, puntos: int, detalle: string}> $criterios
 */
final class PropertyLink extends Model
{
    protected $table = 'clarto_ii_duplicates';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['criterios' => 'array', 'puntuacion' => 'integer'];
    }

    /** The other record of the pair. */
    public function other(string $key): string
    {
        return $this->registro_a === $key ? $this->registro_b : $this->registro_a;
    }
}
