<?php

declare(strict_types=1);

namespace App\Filament;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Liberu\Foundation\Settings\Contracts\SettingDefinition;
use Liberu\Foundation\Settings\Services\ScopedSettings;

/**
 * What each person chose for the sidebar, on every device they sign in from: their favourite screens and whether the
 * menu is folded. Kept in the settings the application already has per user (scoped_settings), saved by the sidebar
 * itself (POST clarto.menu). A favourite is only an address: the menu lists it while the person may open that screen.
 */
final class MenuPreferences implements SettingDefinition
{
    public const MAX_FAVOURITES = 12;

    /** Panel and address of a screen, as PanelScreens::key() gives it: «admin:propietarios». */
    private const SCREEN = '#^[a-z]+:[a-z0-9/_-]{0,120}$#';

    public function __invoke(Request $request): Response
    {
        $data = $request->validate([
            'favoritos' => ['sometimes', 'array', 'max:'.self::MAX_FAVOURITES],
            'favoritos.*' => ['string', 'distinct', 'regex:'.self::SCREEN],
            'plegado' => ['sometimes', 'boolean'],
        ]);
        $chosen = array_intersect_key($data, ['favoritos' => 0, 'plegado' => 0]);
        if (isset($chosen['plegado'])) {
            $chosen['plegado'] = (bool) $chosen['plegado'];
        }
        app(ScopedSettings::class)->put($this, 'user', (string) $request->user()->getKey(), [...self::of($request->user()), ...$chosen]);

        return response()->noContent();
    }

    /** @return array{favoritos: list<string>, plegado: bool|null} null: never chosen, the browser decides */
    public static function of(User $user): array
    {
        return [...['favoritos' => [], 'plegado' => null], ...(array) app(ScopedSettings::class)->resolve('user.menu', ['user' => $user->getKey()], [])];
    }

    public function key(): string
    {
        return 'user.menu';
    }

    public function validate(mixed $value): bool
    {
        return is_array($value) && is_array($value['favoritos'] ?? null) && (is_bool($value['plegado'] ?? null) || ($value['plegado'] ?? null) === null);
    }

    public function secret(): bool
    {
        return false;
    }
}
