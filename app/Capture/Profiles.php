<?php

declare(strict_types=1);

namespace App\Capture;

use App\Capture\Models\Settings;

/**
 * What an advert tells about its owner. Each profile has its own rules, editable from the panel: whether it is used, which
 * goes first when several fit, its threshold, its price range, what is offered, whether a person looks first and whether
 * there is a follow-up.
 */
final class Profiles
{
    /** The one that asks agencies to stay away: never written to unless its owner asks for it later. */
    public const OPPOSED = 'rechaza_agencias';

    private const COMMON = ['activo' => true, 'prioridad' => 9, 'umbral' => null, 'precio_min' => null, 'precio_max' => null, 'servicio_id' => null, 'revisar' => false, 'seguimiento' => true];

    /** @var array<string, array<string, mixed>> umbral: days, or per cent of the price in «bajada» */
    public const ALL = [
        'demanda' => ['prioridad' => 1],
        'bajada' => ['prioridad' => 2, 'umbral' => 1],
        'republicado' => ['prioridad' => 3, 'umbral' => 15],
        'antiguo' => ['prioridad' => 4, 'umbral' => 30],
        'nuevo' => ['prioridad' => 5, 'umbral' => 15],
        self::OPPOSED => ['prioridad' => 6, 'revisar' => true, 'seguimiento' => false],
        'generico' => ['prioridad' => 9],
    ];

    /** @return array{activo: bool, prioridad: int, umbral: ?int, precio_min: ?int, precio_max: ?int, servicio_id: ?int, revisar: bool, seguimiento: bool} */
    public static function rules(Settings $settings, string $profile): array
    {
        return [...self::COMMON, ...self::ALL[$profile] ?? [], ...((array) $settings->get('perfiles'))[$profile] ?? []];
    }

    /** @return array<string, string> */
    public static function names(): array
    {
        return array_combine(array_keys(self::ALL), array_map(fn (string $key): string => __('captacion.perfiles.'.$key), array_keys(self::ALL)));
    }
}
