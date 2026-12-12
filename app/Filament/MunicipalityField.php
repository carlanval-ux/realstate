<?php

declare(strict_types=1);

namespace App\Filament;

use App\Support\Places;
use App\Valuations\Municipalities;
use Closure;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

/**
 * The panel's municipality in the INE's standard form (as /alta and the web's valuations): a search over the official
 * list (the postcode's province, all of Spain without one) that keeps the INE code; the name, and optionally the
 * province, follow from it. A text saved before (no code) is shown as the placeholder and, when it is a municipality,
 * resolved on save; when it is not, it is kept as written.
 */
final class MunicipalityField
{
    /**
     * @param  string  $ine  field holding the INE code
     * @param  string|null  $name  field holding the official name (kept in step; saved even when hidden)
     * @param  string|null  $postcode  field whose province narrows the search and is checked against
     * @param  string|null  $province  field set to the code's province
     */
    public static function make(string $ine, ?string $name = null, ?string $postcode = null, ?string $province = null): Select
    {
        return Select::make($ine)->searchable()->live()
            ->getSearchResultsUsing(fn (string $search, Get $get): array => Places::search($search, $postcode ? $get($postcode) : null))
            ->getOptionLabelUsing(fn (mixed $value): ?string => Places::label((string) $value))
            ->placeholder(fn (Get $get): ?string => $name && filled($get($name)) ? (string) $get($name) : null)
            ->helperText(fn (Get $get, mixed $state): ?string => blank($state) && $name && filled($get($name)) ? __('propietarios.municipio_ine_ayuda') : null)
            ->afterStateUpdated(function (mixed $state, Set $set) use ($name, $province): void {
                if (($official = Municipalities::name((string) $state)) !== null) {
                    $name && $set($name, $official);
                    $province && $set($province, Places::province((string) $state));
                }
            })
            ->dehydrateStateUsing(fn (mixed $state, Get $get): ?string => filled($state) ? (string) $state
                : ($name ? (Places::official($get($name), null, $postcode ? $get($postcode) : null)[0]['ine'] ?? null) : null))
            // A chosen municipality must be of the postcode's province. A text saved before that is not one («Paterna, Burjasot…»)
            // does not block saving: it stays as written, with the hint above.
            ->rule(fn (Get $get): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $postcode): void {
                if (blank($value)) {
                    return;
                }
                [$official, $error] = Places::official(null, (string) $value, $postcode ? $get($postcode) : null);
                if ($official === null && $error !== null) {
                    $fail($error);
                }
            });
    }

    /** The name field that goes with it: typed abroad, the INE's name in Spain (hidden there, still saved). */
    public static function name(string $name, string $ine, ?string $postcode = null, ?Closure $visible = null): TextInput
    {
        return TextInput::make($name)->maxLength(120)->dehydratedWhenHidden()->visible($visible ?? false)
            ->dehydrateStateUsing(fn (mixed $state, Get $get): mixed => ($visible === null || ! $visible($get))
                ? (Municipalities::name((string) $get($ine)) ?? Places::official($state, null, $postcode ? $get($postcode) : null)[0]['nombre'] ?? $state)
                : $state);
    }

    /**
     * Google Places on an address field (only with GOOGLE_PLACES_KEY, see resources/views/clarto/google-places.blade.php):
     * the field names, relative to the address, that a chosen place fills.
     *
     * @param  array{cp?: string, ine?: string, city?: string}  $fill
     */
    public static function places(TextInput $address, array $fill): TextInput
    {
        return $address->extraInputAttributes(['data-places' => json_encode($fill)], merge: true);
    }
}
