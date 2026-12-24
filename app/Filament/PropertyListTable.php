<?php

declare(strict_types=1);

namespace App\Filament;

use App\Support\StatusLabel;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Fieldset;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\BaseFilter;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Liberu\RealEstate\Properties\Domain\DealType;
use Liberu\RealEstate\Properties\Models\Property;

/**
 * The staff's «Inmuebles» list (owner, 24/12/2026): the filters that were missing (web labels, type, town, price…) and
 * every column free to show, hide and move. Hooked in the properties module's PropertyResource; each person's choice of
 * columns is remembered by App\Filament\Concerns\RemembersTableColumns.
 */
final class PropertyListTable
{
    public static function configure(Table $table): Table
    {
        foreach ($table->getColumns() as $column) {
            if (! $column->isToggleable()) {
                $column->toggleable();
            }
        }

        return $table
            ->reorderableColumns()
            ->columnManagerTriggerAction(fn (Action $action): Action => $action->button()->label(__('inmuebles.columnas')))
            ->filtersTriggerAction(fn (Action $action): Action => $action->button()->label(__('inmuebles.filtros')))
            ->filtersFormWidth(Width::FiveExtraLarge)
            ->filtersFormColumns(['default' => 1, 'md' => 2, 'xl' => 3]);
    }

    // ── Columns ─────────────────────────────────────────────────────────────────────────────────────────────────

    public static function tagsColumn(): TextColumn
    {
        return TextColumn::make('clarto_tags')->label(__('catalogo.etiquetas'))->badge()->separator(',')->placeholder('—')
            ->formatStateUsing(fn (string $state): string => self::tags()[$state] ?? $state)
            ->searchable(query: fn (Builder $query, string $search): Builder => self::whereTags($query, self::tagsMatching($search)));
    }

    /** @return list<TextColumn|IconColumn> hidden until someone picks them */
    public static function extraColumns(): array
    {
        $f = fn (string $k): string => __('filament.property.fields.'.$k);

        return [
            IconColumn::make('clarto_featured')->label(__('catalogo.destacado'))->boolean()->sortable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('postal_code')->label($f('postal_code'))->searchable()->sortable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('district.name')->label($f('district_id'))->sortable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('category.name')->label($f('property_category_id'))->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('energy_rating')->label(__('inmuebles.energia'))->sortable()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('internal_notes')->label($f('internal_notes'))->limit(60)->wrap()->toggleable(isToggledHiddenByDefault: true),
            TextColumn::make('updated_at')->label(__('inmuebles.actualizado'))->dateTime()->sortable()->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    // ── Filters ─────────────────────────────────────────────────────────────────────────────────────────────────

    /** @return list<BaseFilter> */
    public static function filters(): array
    {
        $f = fn (string $k): string => __('filament.property.fields.'.$k);

        return [
            SelectFilter::make('clarto_tags')->label(__('catalogo.etiquetas'))->multiple()->options(fn (): array => self::tags())
                ->query(fn (Builder $query, array $data): Builder => filled($data['values'] ?? null) ? self::whereTags($query, (array) $data['values']) : $query),
            TernaryFilter::make('clarto_featured')->label(__('catalogo.destacado')),
            SelectFilter::make('property_type')->label($f('property_type'))->multiple()->options(fn (): array => self::types()),
            SelectFilter::make('deal_type')->label($f('deal_type'))
                ->options(fn (): array => collect(DealType::cases())->mapWithKeys(fn (DealType $d): array => [$d->value => __('filament.property.deal_types.'.$d->value)])->all()),
            SelectFilter::make('city_id')->label($f('city_id'))->multiple()->options(fn (): array => self::cities()),
            self::range('precio', $f('price'), 'priceRange', '€'),
            self::range('superficie', __('inmuebles.superficie'), 'areaRange', 'm²'),
            self::range('dormitorios', $f('bedrooms'), 'bedrooms'),
            self::range('banos', $f('bathrooms'), 'bathrooms'),
            self::created(),
        ];
    }

    private static function range(string $name, string $label, string $scope, string $unit = ''): Filter
    {
        $number = fn (mixed $value): ?float => is_numeric($value) ? (float) $value : null;
        $text = fn (float $value): string => trim(number_format($value, 0, ',', '.').' '.$unit);

        return Filter::make($name)
            ->schema([Fieldset::make($label)->columns(2)->schema([
                TextInput::make('min')->label(__('inmuebles.desde'))->numeric()->minValue(0)->suffix($unit ?: null),
                TextInput::make('max')->label(__('inmuebles.hasta'))->numeric()->minValue(0)->suffix($unit ?: null),
            ])])
            ->query(fn (Builder $query, array $data): Builder => $query->{$scope}($number($data['min'] ?? null), $number($data['max'] ?? null)))
            ->indicateUsing(function (array $data) use ($label, $number, $text): ?string {
                [$min, $max] = [$number($data['min'] ?? null), $number($data['max'] ?? null)];
                $parts = array_filter([
                    $min !== null ? __('inmuebles.desde_valor', ['valor' => $text($min)]) : null,
                    $max !== null ? __('inmuebles.hasta_valor', ['valor' => $text($max)]) : null,
                ]);

                return $parts === [] ? null : $label.': '.implode(' ', $parts);
            });
    }

    /** Date the listing was added; whole days in Madrid time. */
    private static function created(): Filter
    {
        $day = fn (mixed $value): ?Carbon => filled($value) ? rescue(fn (): Carbon => Carbon::parse((string) $value, 'Europe/Madrid')->startOfDay(), null, false) : null;

        return Filter::make('alta')
            ->schema([Fieldset::make(__('inmuebles.alta'))->columns(2)->schema([
                DatePicker::make('desde')->label(__('inmuebles.desde')),
                DatePicker::make('hasta')->label(__('inmuebles.hasta')),
            ])])
            ->query(fn (Builder $query, array $data): Builder => $query
                ->when($day($data['desde'] ?? null), fn (Builder $q, Carbon $d): Builder => $q->where($q->qualifyColumn('created_at'), '>=', $d->utc()))
                ->when($day($data['hasta'] ?? null), fn (Builder $q, Carbon $d): Builder => $q->where($q->qualifyColumn('created_at'), '<', $d->addDay()->utc())))
            ->indicateUsing(function (array $data) use ($day): ?string {
                [$from, $to] = [$day($data['desde'] ?? null), $day($data['hasta'] ?? null)];
                $parts = array_filter([
                    $from ? __('inmuebles.desde_valor', ['valor' => $from->format('d/m/Y')]) : null,
                    $to ? __('inmuebles.hasta_valor', ['valor' => $to->format('d/m/Y')]) : null,
                ]);

                return $parts === [] ? null : __('inmuebles.alta').': '.implode(' ', $parts);
            });
    }

    // ── Search helpers ──────────────────────────────────────────────────────────────────────────────────────────

    /** «PR-2600001» in the search box. */
    public static function searchReference(Builder $query, string $search): Builder
    {
        return $query->where($query->qualifyColumn('clarto_reference'), 'like', '%'.$search.'%');
    }

    /** «piso», not only the stored «apartment». */
    public static function searchType(Builder $query, string $search): Builder
    {
        return $query->whereIn($query->qualifyColumn('property_type'), self::matching(self::types(), $search));
    }

    /** @return array<string, string> web label key => name (config catalogo.etiquetas) */
    private static function tags(): array
    {
        return collect((array) config('catalogo.etiquetas'))->mapWithKeys(fn (string $tag): array => [$tag => __('catalogo.etiqueta.'.$tag)])->all();
    }

    /** @return list<string> labels whose name, or the way the team calls them («oportunidad de inversión»), has the text */
    private static function tagsMatching(string $search): array
    {
        $synonyms = (array) __('inmuebles.sinonimos');

        return self::matching(collect(self::tags())->map(fn (string $name, string $tag): string => $name.' '.($synonyms[$tag] ?? ''))->all(), $search);
    }

    /** @return array<string, string> */
    private static function types(): array
    {
        return collect(Property::TYPES)->mapWithKeys(fn (string $label, string $key): array => [$key => StatusLabel::propertyType($key, $label)])->all();
    }

    /** @return array<int, string> only the towns with a listing of this company */
    private static function cities(): array
    {
        return Property::query()->forTeam(auth()->user()?->current_team_id ?? 0)->whereNotNull('city_id')->select('city_id')->distinct()->with('city')->get()
            ->filter(fn (Property $p): bool => $p->city !== null)->mapWithKeys(fn (Property $p): array => [$p->city_id => (string) $p->city->name])->sort()->all();
    }

    /**
     * @param  array<string, string>  $names
     * @return list<string> keys whose name has the text, without minding accents or capitals
     */
    private static function matching(array $names, string $search): array
    {
        $needle = Str::lower(Str::ascii(trim($search)));

        return $needle === '' ? [] : array_keys(array_filter($names, fn (string $name): bool => str_contains(Str::lower(Str::ascii($name)), $needle)));
    }

    /**
     * Listings with any of the labels (stored comma-separated, «a,b»); none given = none found.
     *
     * @param  list<string>  $tags
     */
    private static function whereTags(Builder $query, array $tags): Builder
    {
        $column = $query->qualifyColumn('clarto_tags');

        return $query->where(function (Builder $query) use ($tags, $column): void {
            $query->whereIn($column, $tags);
            foreach ($tags as $tag) {
                $query->orWhere($column, 'like', $tag.',%')->orWhere($column, 'like', '%,'.$tag)->orWhere($column, 'like', '%,'.$tag.',%');
            }
        });
    }
}
