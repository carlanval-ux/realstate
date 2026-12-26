<?php

declare(strict_types=1);

namespace App\Filament\Casafari;

use App\Casafari\Models\Report;
use App\Casafari\Spending;
use App\Intelligence\IntelligenceAccess;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Liberu\RealEstate\Properties\Models\Property;

/** «CASAFARI › Informes»: a home from its advert, one of ours against its comparables, or the market of a place. */
final class ReportsPage extends Page implements HasTable
{
    use InCasafariMenu;
    use InteractsWithTable;

    protected static string|BackedEnum|null $navigationIcon = 'heroicon-o-document-chart-bar';

    protected static ?int $navigationSort = 20;

    protected static ?string $slug = 'inteligencia/casafari/informes';

    public static function getNavigationLabel(): string
    {
        return __('casafari.informes.menu');
    }

    public function getTitle(): string
    {
        return __('casafari.informes.titulo');
    }

    public static function canAccess(): bool
    {
        return self::may(IntelligenceAccess::COMPARABLES);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->missingKey(), Text::make(__('casafari.informes.ayuda')), EmbeddedTable::make()]);
    }

    protected function getHeaderActions(): array
    {
        $t = fn (string $key): string => __('casafari.informes.'.$key);

        return [
            $this->paidAction('informe_anuncio', 'anuncio', [
                TextInput::make('enlace')->label($t('enlace'))->helperText($t('enlace_ayuda'))->url()->required()->maxLength(2000),
                Toggle::make('valoracion')->label($t('con_valoracion'))->default(true)->live(),
            ])->label($t('nuevo_anuncio'))->icon('heroicon-m-link'),
            $this->paidAction('informe_cartera', 'cartera', [
                Select::make('property_id')->label($t('inmueble'))->required()->searchable()
                    ->options(fn (): array => Property::query()->where('team_id', Filament::getTenant()?->getKey())->latest('id')->get()
                        ->mapWithKeys(fn (Property $p): array => [$p->getKey() => implode(' · ', array_filter([rescue(fn (): string => $p->reference(), null, false), $p->title]))])->all()),
            ])->label($t('nuevo_cartera'))->icon('heroicon-m-home-modern')->color('gray'),
            $this->paidAction('informe_zona', 'zona', [
                $this->placeField(),
                Select::make('operacion')->label(__('casafari.particulares.operacion'))->required()->default('sale')->selectablePlaceholder(false)
                    ->options(['sale' => __('casafari.operaciones.sale'), 'rent' => __('casafari.operaciones.rent')]),
                Select::make('grupo')->label($t('tipo_inmueble'))->required()->default('vivienda')->selectablePlaceholder(false)
                    ->options(['vivienda' => __('casafari.grupos.vivienda'), 'casa' => __('casafari.grupos.casa')]),
            ])->label($t('nuevo_zona'))->icon('heroicon-m-map')->color('gray'),
        ];
    }

    public function table(Table $table): Table
    {
        $t = fn (string $key): string => __('casafari.informes.'.$key);
        $kinds = ['anuncio' => $t('tipo_anuncio'), 'cartera' => $t('tipo_cartera'), 'zona' => $t('tipo_zona'), 'consulta' => $t('tipo_consulta')];

        return $table->stackedOnMobile()
            ->query(fn (): Builder => Report::query()->where('team_id', Filament::getTenant()?->getKey())->with('user'))
            ->columns([
                TextColumn::make('created_at')->label($t('fecha'))->dateTime('d/m/Y H:i', 'Europe/Madrid')->sortable(),
                TextColumn::make('titulo')->label($t('informe'))->wrap()->searchable(),
                TextColumn::make('tipo')->label($t('tipo'))->badge()->formatStateUsing(fn (string $state): string => $kinds[$state] ?? $state),
                TextColumn::make('user.name')->label($t('autor'))->placeholder('—'),
                TextColumn::make('tokens')->label($t('coste'))->formatStateUsing(fn (int $state): string => Spending::euros($state))->sortable()->toggleable(),
            ])
            ->filters([SelectFilter::make('tipo')->label($t('tipo'))->options($kinds)])
            ->recordUrl(fn (Report $record): string => ReportPage::getUrl(['informe' => $record->getKey()]))
            ->emptyStateHeading($t('vacio'))->emptyStateDescription($t('vacio_ayuda'))
            ->defaultSort('id', 'desc');
    }
}
