<?php

declare(strict_types=1);

namespace App\Intelligence\Data\Models\Concerns;

use InvalidArgumentException;

/**
 * Built, useful and cadastral surfaces kept apart, each with its origin (§3.1, §5). The cadastral surface is never
 * the useful one: a useful surface whose origin is Catastro is refused, and so is any surface without an origin.
 */
trait HasSurfaces
{
    public const SURFACES = ['construida', 'util', 'catastral'];

    /** Where a surface may come from. */
    public const SURFACE_ORIGINS = ['catastro', 'ficha', 'declarado', 'visita', 'proveedor', 'anuncio', 'escritura'];

    public static function bootHasSurfaces(): void
    {
        static::saving(function (self $model): void {
            foreach (self::SURFACES as $surface) {
                $value = $model->getAttribute("superficie_{$surface}");
                $origin = $model->getAttribute("superficie_{$surface}_origen");
                if ($value !== null && ! in_array($origin, self::SURFACE_ORIGINS, true)) {
                    throw new InvalidArgumentException(__('inteligencia.errores.superficie_sin_origen', ['superficie' => $surface]));
                }
            }
            if ($model->getAttribute('superficie_util') !== null && $model->getAttribute('superficie_util_origen') === 'catastro') {
                throw new InvalidArgumentException(__('inteligencia.errores.catastral_no_es_util'));
            }
        });
    }

    /** Relative gap between the declared built surface and the cadastral one (0.12 = 12 %), or null. */
    public function surfaceDiscrepancy(): ?float
    {
        $built = (float) $this->getAttribute('superficie_construida');
        $cadastral = (float) $this->getAttribute('superficie_catastral');

        return $built > 0 && $cadastral > 0 ? round(abs($built - $cadastral) / $cadastral, 4) : null;
    }
}
